<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use App\Service\OAuth\Exception\OAuthConfigurationException;
use App\Service\OAuth\Exception\OAuthFlowException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Handles the authorization code flow with PKCE and a single-use,
 * session-bound state. Authorization codes and tokens never appear in
 * exception messages or logs.
 */
final readonly class OAuthFlowService
{
    private const MAX_CODE_LENGTH = 4096;

    public function __construct(
        private OAuthProviderConfigProvider $configs,
        private OAuthClientFactory $clientFactory,
        private OAuthStateStorageInterface $stateStorage,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Creates the provider authorization URL and stores state plus PKCE
     * verifier in the session for the callback.
     *
     * @throws OAuthConfigurationException
     * @throws OAuthFlowException
     */
    public function startAuthorization(OAuthProvider $provider, ?string $accountId = null): string
    {
        $config = $this->configs->get($provider);
        $normalizedAccountId = $this->normalizeAccountId($accountId);
        $state = bin2hex(random_bytes(32));
        $client = $this->clientFactory->create($config);

        $authorizationUrl = $client->getAuthorizationUrl(array_merge(
            $config->authorizationParameters,
            ['state' => $state],
        ));

        $pkceVerifier = $client->getPkceCode();

        if (null === $pkceVerifier || '' === $pkceVerifier) {
            throw new OAuthFlowException('PKCE verifier was not generated.', 'OAUTH_FLOW_FAILED');
        }

        $this->stateStorage->save(new OAuthAuthorizationState(
            provider: $provider,
            state: $state,
            codeVerifier: $pkceVerifier,
            createdAt: $this->clock->now(),
            accountId: $normalizedAccountId,
        ));

        return $authorizationUrl;
    }

    /**
     * Validates the callback state and exchanges the authorization code for
     * tokens using the stored PKCE verifier.
     *
     * @throws OAuthFlowException
     * @throws OAuthConfigurationException
     */
    public function completeAuthorization(
        OAuthProvider $provider,
        string $state,
        ?string $code,
        ?string $error = null,
    ): OAuthAuthorizationResult {
        $stored = $this->stateStorage->consume($provider, $state);

        if (null !== $error && '' !== trim($error)) {
            $errorCode = 'access_denied' === $error ? 'OAUTH_ACCESS_DENIED' : 'OAUTH_AUTHORIZATION_FAILED';

            throw new OAuthFlowException('Authorization was not granted.', $errorCode);
        }

        $normalizedCode = null === $code ? '' : trim($code);

        if ('' === $normalizedCode || \strlen($normalizedCode) > self::MAX_CODE_LENGTH) {
            throw new OAuthFlowException('Authorization code is missing or invalid.', 'OAUTH_CODE_INVALID');
        }

        $config = $this->configs->get($provider);
        $client = $this->clientFactory->create($config);
        $client->setPkceCode($stored->codeVerifier);

        try {
            $token = $client->getAccessToken('authorization_code', ['code' => $normalizedCode]);
        } catch (IdentityProviderException $exception) {
            if ('invalid_grant' === strtolower($exception->getMessage())) {
                throw new OAuthFlowException('Authorization code is invalid or expired.', 'OAUTH_CODE_INVALID');
            }

            throw new OAuthFlowException('Authorization code exchange failed.', 'OAUTH_CODE_EXCHANGE_FAILED');
        } catch (\Throwable) {
            throw new OAuthFlowException('Authorization code exchange failed.', 'OAUTH_CODE_EXCHANGE_FAILED');
        }

        $accessToken = $token->getToken();

        if ('' === $accessToken) {
            throw new OAuthFlowException('Token response is invalid.', 'OAUTH_TOKEN_RESPONSE_INVALID');
        }

        $expires = $token->getExpires();

        if (null === $expires) {
            throw new OAuthFlowException('Token response is invalid.', 'OAUTH_TOKEN_RESPONSE_INVALID');
        }

        $expiresIn = max(1, $expires - time());
        $expiresAt = $this->addSeconds($this->clock->now(), $expiresIn);
        $refreshToken = $token->getRefreshToken();

        if (null !== $refreshToken && '' === $refreshToken) {
            $refreshToken = null;
        }

        $values = $token->getValues();

        if (isset($values['scope']) && \is_string($values['scope'])) {
            $grantedScopes = preg_split('/\s+/', trim($values['scope'])) ?: [];
            $grantedScopes = array_values(array_filter($grantedScopes, static fn (string $scope): bool => '' !== $scope));
            $normalizeScope = static fn (string $scope): string => strtolower(rtrim($scope, '/'));
            $normalizedGranted = array_map($normalizeScope, $grantedScopes);

            foreach ($config->scopes as $requiredScope) {
                // Microsoft never returns offline_access in the granted scope
                // list; it only controls refresh-token issuance, which is
                // checked separately when tokens are stored.
                if ('offline_access' === $normalizeScope($requiredScope)) {
                    continue;
                }

                if (!\in_array($normalizeScope($requiredScope), $normalizedGranted, true)) {
                    throw new OAuthFlowException('Required scopes were not granted.', 'OAUTH_SCOPE_MISSING');
                }
            }
        }

        return new OAuthAuthorizationResult(
            tokens: new OAuthTokenSet($accessToken, $refreshToken, $expiresAt),
            accountId: $stored->accountId,
        );
    }

    private function normalizeAccountId(?string $accountId): ?string
    {
        if (null === $accountId) {
            return null;
        }

        try {
            return Uuid::fromString($accountId)->toRfc4122();
        } catch (\InvalidArgumentException) {
            throw new OAuthFlowException('Invalid account reference.', 'OAUTH_INVALID_ACCOUNT');
        }
    }

    private function addSeconds(\DateTimeImmutable $time, int $seconds): \DateTimeImmutable
    {
        return $time->modify(\sprintf('+%d seconds', $seconds));
    }
}
