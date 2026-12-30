<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use App\Entity\Account;
use App\Enum\AccountStatus;
use App\Enum\AuthType;
use App\Service\Crypto\EncryptionService;
use App\Service\Crypto\Exception\DecryptionFailedException;
use App\Service\OAuth\Exception\OAuthConfigurationException;
use App\Service\OAuth\Exception\OAuthFlowException;
use App\Service\OAuth\Exception\OAuthReconnectRequiredException;
use App\Service\OAuth\Exception\OAuthTransientException;
use Doctrine\ORM\EntityManagerInterface;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;

/**
 * Stores OAuth2 tokens encrypted, refreshes access tokens under a cross-process
 * account lock, re-checks state after acquiring the lock, and applies a
 * persisted exponential backoff for transient failures. invalid_grant marks the
 * account as disconnected instead of retrying forever. Tokens, authorization
 * codes, and provider error descriptions are never logged or put in exception
 * messages.
 */
final readonly class OAuthTokenService
{
    private const EXPIRY_LEEWAY_SECONDS = 60;
    private const BASE_BACKOFF_SECONDS = 30;
    private const MAX_BACKOFF_SECONDS = 900;
    private const MAX_FAILURE_COUNT = 10;
    private const INITIAL_TOKEN_LOCK_WAIT_SECONDS = 20.0;

    public function __construct(
        private OAuthProviderConfigProvider $configs,
        private OAuthClientFactory $clientFactory,
        private EncryptionService $encryption,
        private EntityManagerInterface $entityManager,
        private OAuthTokenRefreshLock $refreshLock,
        private ClockInterface $clock,
        private LoggerInterface $logger = new NullLogger(),
        private float $lockWaitSeconds = 5.0,
    ) {
        if ($lockWaitSeconds < 0) {
            throw new \InvalidArgumentException('Lock wait time must not be negative.');
        }
    }

    /**
     * Stores the initial token pair after a successful authorization. An
     * existing refresh token is preserved when a reconnect response omits it.
     * Uses the same per-account lock as refreshes so a concurrent refresh
     * cannot overwrite fresh tokens or disconnect the account after reconnect.
     *
     * @throws OAuthConfigurationException
     * @throws OAuthFlowException
     * @throws OAuthTransientException
     */
    public function storeInitialTokens(Account $account, OAuthTokenSet $tokens): void
    {
        $this->resolveOAuthProvider($account);
        $lockWaitSeconds = 0.0 === $this->lockWaitSeconds
            ? 0.0
            : max($this->lockWaitSeconds, self::INITIAL_TOKEN_LOCK_WAIT_SECONDS);
        $lock = $this->refreshLock->acquire($account->getId()->toRfc4122(), $lockWaitSeconds);

        if (null === $lock) {
            throw new OAuthTransientException('OAuth token refresh is already in progress.', 'OAUTH_REFRESH_IN_PROGRESS');
        }

        try {
            if ($this->entityManager->contains($account)) {
                $this->entityManager->refresh($account);
            }

            if (
                (null === $tokens->refreshToken || '' === $tokens->refreshToken)
                && (null === $account->getEncryptedRefreshToken() || '' === $account->getEncryptedRefreshToken())
            ) {
                throw new OAuthFlowException('Authorization response did not include a refresh token.', 'OAUTH_REFRESH_TOKEN_MISSING');
            }

            $account->setEncryptedAccessToken($this->encryption->encrypt($tokens->accessToken));

            if (null !== $tokens->refreshToken && '' !== $tokens->refreshToken) {
                $account->setEncryptedRefreshToken($this->encryption->encrypt($tokens->refreshToken));
            }

            $account->setTokenExpiresAt($tokens->expiresAt);
            $account->setTokenRefreshFailureCount(0);
            $account->setTokenRefreshRetryAt(null);
            $account->setStatus(AccountStatus::Connected);
            $account->setLastSyncError(null);
            $this->entityManager->flush();
        } finally {
            $lock->release();
        }
    }

    /**
     * Returns a valid access token, refreshing it when expired or close to
     * expiry.
     *
     * @throws OAuthConfigurationException
     * @throws OAuthReconnectRequiredException
     * @throws OAuthTransientException
     */
    public function getValidAccessToken(Account $account): string
    {
        $oauthProvider = $this->resolveOAuthProvider($account);
        $now = $this->clock->now();
        $accessToken = $this->readUsableAccessToken($account, $now);

        if (null !== $accessToken) {
            return $accessToken;
        }

        $retryAt = $account->getTokenRefreshRetryAt();

        if (null !== $retryAt && $now < $retryAt) {
            throw new OAuthTransientException('OAuth token refresh is backing off.', 'OAUTH_REFRESH_BACKOFF', $retryAt);
        }

        if (null === $account->getEncryptedRefreshToken() || '' === $account->getEncryptedRefreshToken()) {
            $this->markReconnectRequired($account);
            $this->logger->warning('OAuth token refresh failed; reconnect required.', [
                'account_id' => $account->getId()->toRfc4122(),
                'error_code' => 'OAUTH_RECONNECT_REQUIRED',
            ]);

            throw new OAuthReconnectRequiredException();
        }

        $lock = $this->refreshLock->acquire($account->getId()->toRfc4122(), $this->lockWaitSeconds);

        if (null === $lock) {
            throw new OAuthTransientException('OAuth token refresh is already in progress.', 'OAUTH_REFRESH_IN_PROGRESS');
        }

        try {
            if ($this->entityManager->contains($account)) {
                $this->entityManager->refresh($account);
            }

            $now = $this->clock->now();
            $accessToken = $this->readUsableAccessToken($account, $now);

            if (null !== $accessToken) {
                return $accessToken;
            }

            $retryAt = $account->getTokenRefreshRetryAt();

            if (null !== $retryAt && $now < $retryAt) {
                throw new OAuthTransientException('OAuth token refresh is backing off.', 'OAUTH_REFRESH_BACKOFF', $retryAt);
            }

            $encryptedRefreshToken = $account->getEncryptedRefreshToken();

            if (null === $encryptedRefreshToken || '' === $encryptedRefreshToken) {
                $this->markReconnectRequired($account);
                $this->logger->warning('OAuth token refresh failed; reconnect required.', [
                    'account_id' => $account->getId()->toRfc4122(),
                    'error_code' => 'OAUTH_RECONNECT_REQUIRED',
                ]);

                throw new OAuthReconnectRequiredException();
            }

            try {
                $refreshToken = $this->encryption->decrypt($encryptedRefreshToken);
            } catch (DecryptionFailedException) {
                $this->markReconnectRequired($account);
                $this->logger->warning('OAuth token refresh failed; reconnect required.', [
                    'account_id' => $account->getId()->toRfc4122(),
                    'error_code' => 'OAUTH_RECONNECT_REQUIRED',
                ]);

                throw new OAuthReconnectRequiredException();
            }

            $config = $this->configs->get($oauthProvider);
            $client = $this->clientFactory->create($config);

            try {
                $token = $client->getAccessToken('refresh_token', ['refresh_token' => $refreshToken]);
            } catch (IdentityProviderException $exception) {
                if ('invalid_grant' === strtolower($exception->getMessage())) {
                    $this->markReconnectRequired($account);
                    $this->logger->warning('OAuth token refresh was rejected; reconnect required.', [
                        'account_id' => $account->getId()->toRfc4122(),
                        'error_code' => 'OAUTH_RECONNECT_REQUIRED',
                    ]);

                    throw new OAuthReconnectRequiredException();
                }

                throw $this->failRefresh($account, $now);
            } catch (\Throwable) {
                throw $this->failRefresh($account, $now);
            }

            $newAccessToken = $token->getToken();
            $expires = $token->getExpires();

            if ('' === $newAccessToken || null === $expires) {
                throw $this->failRefresh($account, $now);
            }

            $expiresIn = max(1, $expires - time());
            $expiresAt = $this->addSeconds($now, $expiresIn);
            $account->setEncryptedAccessToken($this->encryption->encrypt($newAccessToken));
            $newRefreshToken = $token->getRefreshToken();

            if (null !== $newRefreshToken && '' !== $newRefreshToken) {
                $account->setEncryptedRefreshToken($this->encryption->encrypt($newRefreshToken));
            }

            $account->setTokenExpiresAt($expiresAt);
            $account->setTokenRefreshFailureCount(0);
            $account->setTokenRefreshRetryAt(null);
            $account->setStatus(AccountStatus::Connected);
            $account->setLastSyncError(null);
            $this->entityManager->flush();

            return $newAccessToken;
        } finally {
            $lock->release();
        }
    }

    /**
     * @throws OAuthConfigurationException
     */
    private function resolveOAuthProvider(Account $account): OAuthProvider
    {
        if (AuthType::OAuth2 !== $account->getAuthType()) {
            throw new OAuthConfigurationException('Account is not configured for OAuth2.', 'OAUTH_AUTH_TYPE_INVALID');
        }

        $provider = OAuthProvider::fromMailProvider($account->getProvider());

        if (null === $provider) {
            throw new OAuthConfigurationException('Account provider does not support OAuth2.', 'OAUTH_PROVIDER_UNSUPPORTED');
        }

        return $provider;
    }

    /**
     * @throws OAuthReconnectRequiredException
     */
    private function readUsableAccessToken(Account $account, \DateTimeImmutable $now): ?string
    {
        $encryptedAccessToken = $account->getEncryptedAccessToken();

        if (null === $encryptedAccessToken || '' === $encryptedAccessToken) {
            return null;
        }

        try {
            $accessToken = $this->encryption->decrypt($encryptedAccessToken);
        } catch (DecryptionFailedException) {
            $this->markReconnectRequired($account);
            $this->logger->warning('OAuth access token could not be decrypted; reconnect required.', [
                'account_id' => $account->getId()->toRfc4122(),
                'error_code' => 'OAUTH_RECONNECT_REQUIRED',
            ]);

            throw new OAuthReconnectRequiredException();
        }

        $expiresAt = $account->getTokenExpiresAt();

        if (null === $expiresAt) {
            return null;
        }

        $leewayDeadline = $this->addSeconds($now, self::EXPIRY_LEEWAY_SECONDS);

        return $expiresAt > $leewayDeadline ? $accessToken : null;
    }

    private function markReconnectRequired(Account $account): void
    {
        $account->setEncryptedAccessToken(null);
        $account->setEncryptedRefreshToken(null);
        $account->setTokenExpiresAt(null);
        $account->setTokenRefreshFailureCount(0);
        $account->setTokenRefreshRetryAt(null);
        $account->setStatus(AccountStatus::Disconnected);
        $account->setLastSyncError('OAUTH_RECONNECT_REQUIRED');
        $this->entityManager->flush();
    }

    private function failRefresh(Account $account, \DateTimeImmutable $now): OAuthTransientException
    {
        $failureCount = min(self::MAX_FAILURE_COUNT, $account->getTokenRefreshFailureCount() + 1);
        $backoffSeconds = min(self::MAX_BACKOFF_SECONDS, self::BASE_BACKOFF_SECONDS * (2 ** ($failureCount - 1)));
        $retryAt = $this->addSeconds($now, $backoffSeconds);

        $account->setTokenRefreshFailureCount($failureCount);
        $account->setTokenRefreshRetryAt($retryAt);
        $account->setStatus(AccountStatus::Error);
        $account->setLastSyncError('OAUTH_REFRESH_FAILED');
        $this->entityManager->flush();

        $this->logger->warning('OAuth token refresh failed.', [
            'account_id' => $account->getId()->toRfc4122(),
            'error_code' => 'OAUTH_REFRESH_FAILED',
            'retry_after_seconds' => $backoffSeconds,
        ]);

        return new OAuthTransientException('OAuth token refresh failed.', 'OAUTH_REFRESH_FAILED', $retryAt);
    }

    private function addSeconds(\DateTimeImmutable $time, int $seconds): \DateTimeImmutable
    {
        return $time->modify(\sprintf('+%d seconds', $seconds));
    }
}
