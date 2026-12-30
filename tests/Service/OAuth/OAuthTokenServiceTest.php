<?php

declare(strict_types=1);

namespace App\Tests\Service\OAuth;

use App\Entity\Account;
use App\Enum\AccountStatus;
use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use App\Service\Crypto\EncryptionService;
use App\Service\OAuth\Exception\OAuthConfigurationException;
use App\Service\OAuth\Exception\OAuthFlowException;
use App\Service\OAuth\Exception\OAuthReconnectRequiredException;
use App\Service\OAuth\Exception\OAuthTransientException;
use App\Service\OAuth\OAuthClientFactory;
use App\Service\OAuth\OAuthProviderConfigProvider;
use App\Service\OAuth\OAuthTokenRefreshLock;
use App\Service\OAuth\OAuthTokenService;
use App\Service\OAuth\OAuthTokenSet;
use App\Tests\Support\RecordingHttpClient;
use App\Tests\Support\RecordingLogger;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\DoctrineDbalPostgreSqlStore;

final class OAuthTokenServiceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private EncryptionService $encryption;
    private MockClock $clock;
    private OAuthProviderConfigProvider $configs;
    private OAuthTokenRefreshLock $refreshLock;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->encryption = $container->get(EncryptionService::class);
        $this->clock = new MockClock('2026-12-30 12:00:00');
        $this->configs = new OAuthProviderConfigProvider(
            googleClientId: 'google-client-id',
            googleClientSecret: 'google-client-secret',
            googleRedirectUri: 'https://mailhub.example.com/oauth/callback/google',
            microsoftClientId: 'microsoft-client-id',
            microsoftClientSecret: 'microsoft-client-secret',
            microsoftRedirectUri: 'https://mailhub.example.com/oauth/callback/microsoft',
            microsoftTenant: 'common',
        );
        $this->refreshLock = new OAuthTokenRefreshLock(
            new LockFactory(new DoctrineDbalPostgreSqlStore($this->connection)),
            60.0,
        );
        $this->cleanupDatabase();
    }

    protected function tearDown(): void
    {
        $this->cleanupDatabase();
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testStoreInitialTokensEncryptsTokensAndResetsState(): void
    {
        $account = $this->createPersistedAccount();
        $account->setTokenRefreshFailureCount(3);
        $account->setTokenRefreshRetryAt($this->clock->now()->modify('+5 minutes'));
        $account->setStatus(AccountStatus::Error);
        $account->setLastSyncError('OAUTH_REFRESH_FAILED');
        $this->entityManager->flush();

        $expiresAt = $this->clock->now()->modify('+1 hour');
        $this->createService($this->http())->storeInitialTokens(
            $account,
            new OAuthTokenSet('access-token-value', 'refresh-token-value', $expiresAt),
        );

        self::assertSame(AccountStatus::Connected, $account->getStatus());
        self::assertNull($account->getLastSyncError());
        self::assertSame(0, $account->getTokenRefreshFailureCount());
        self::assertNull($account->getTokenRefreshRetryAt());
        self::assertSame($expiresAt, $account->getTokenExpiresAt());
        self::assertNotNull($account->getEncryptedAccessToken());
        self::assertNotNull($account->getEncryptedRefreshToken());
        self::assertNotSame('access-token-value', $account->getEncryptedAccessToken());
        self::assertNotSame('refresh-token-value', $account->getEncryptedRefreshToken());
        self::assertSame('access-token-value', $this->encryption->decrypt((string) $account->getEncryptedAccessToken()));
        self::assertSame('refresh-token-value', $this->encryption->decrypt((string) $account->getEncryptedRefreshToken()));

        $row = $this->connection->fetchAssociative(
            'SELECT encrypted_access_token, encrypted_refresh_token FROM account WHERE id = ?',
            [$account->getId()->toRfc4122()],
        );
        self::assertIsArray($row);
        self::assertStringNotContainsString('access-token-value', (string) json_encode($row));
        self::assertStringNotContainsString('refresh-token-value', (string) json_encode($row));
    }

    public function testStoreInitialTokensRequiresRefreshTokenForNewAccount(): void
    {
        $account = $this->createPersistedAccount();

        try {
            $this->createService($this->http())->storeInitialTokens(
                $account,
                new OAuthTokenSet('access-token-value', null, $this->clock->now()->modify('+1 hour')),
            );
            self::fail('Expected missing refresh token error.');
        } catch (OAuthFlowException $exception) {
            self::assertSame('OAUTH_REFRESH_TOKEN_MISSING', $exception->getErrorCode());
        }

        self::assertNull($account->getEncryptedAccessToken());
        self::assertNull($account->getEncryptedRefreshToken());
    }

    public function testStoreInitialTokensPreservesExistingRefreshTokenWhenReconnectOmitsIt(): void
    {
        $account = $this->createPersistedAccount();
        $service = $this->createService($this->http());
        $service->storeInitialTokens(
            $account,
            new OAuthTokenSet('old-access', 'old-refresh', $this->clock->now()->modify('-1 hour')),
        );

        $service->storeInitialTokens(
            $account,
            new OAuthTokenSet('new-access', null, $this->clock->now()->modify('+1 hour')),
        );

        self::assertSame('new-access', $this->encryption->decrypt((string) $account->getEncryptedAccessToken()));
        self::assertSame('old-refresh', $this->encryption->decrypt((string) $account->getEncryptedRefreshToken()));
    }

    public function testStoreInitialTokensWaitsForRefreshLockAndDoesNotOverwriteWhileLocked(): void
    {
        $account = $this->createPersistedAccount();
        $service = $this->createService($this->http());
        $service->storeInitialTokens(
            $account,
            new OAuthTokenSet('old-access', 'old-refresh', $this->clock->now()->modify('-1 hour')),
        );
        $heldLock = $this->refreshLock->acquire($account->getId()->toRfc4122(), 0.0);
        self::assertNotNull($heldLock);

        try {
            try {
                $service->storeInitialTokens(
                    $account,
                    new OAuthTokenSet('new-access', 'new-refresh', $this->clock->now()->modify('+1 hour')),
                );
                self::fail('Expected refresh-in-progress exception.');
            } catch (OAuthTransientException $exception) {
                self::assertSame('OAUTH_REFRESH_IN_PROGRESS', $exception->getErrorCode());
            }
        } finally {
            $heldLock->release();
        }

        self::assertSame('old-access', $this->encryption->decrypt((string) $account->getEncryptedAccessToken()));
        self::assertSame('old-refresh', $this->encryption->decrypt((string) $account->getEncryptedRefreshToken()));

        $service->storeInitialTokens(
            $account,
            new OAuthTokenSet('new-access', 'new-refresh', $this->clock->now()->modify('+1 hour')),
        );

        self::assertSame('new-access', $this->encryption->decrypt((string) $account->getEncryptedAccessToken()));
        self::assertSame('new-refresh', $this->encryption->decrypt((string) $account->getEncryptedRefreshToken()));
    }

    public function testStoreInitialTokensReloadsStateBeforePreservingExistingRefreshToken(): void
    {
        $account = $this->createPersistedAccount();
        $service = $this->createService($this->http());
        $service->storeInitialTokens(
            $account,
            new OAuthTokenSet('old-access', 'old-refresh', $this->clock->now()->modify('-1 hour')),
        );
        $this->connection->executeStatement(
            'UPDATE account SET encrypted_refresh_token = ? WHERE id = ?',
            [$this->encryption->encrypt('database-refresh-token'), $account->getId()->toRfc4122()],
        );

        $service->storeInitialTokens(
            $account,
            new OAuthTokenSet('new-access', null, $this->clock->now()->modify('+1 hour')),
        );

        self::assertSame('new-access', $this->encryption->decrypt((string) $account->getEncryptedAccessToken()));
        self::assertSame('database-refresh-token', $this->encryption->decrypt((string) $account->getEncryptedRefreshToken()));
    }

    public function testExpiredTokenWithoutRefreshTokenRequiresReconnectWithoutHttpRequest(): void
    {
        $account = $this->createPersistedAccount();
        $account->setEncryptedAccessToken($this->encryption->encrypt('expired-access-token'));
        $account->setTokenExpiresAt($this->clock->now()->modify('-1 hour'));
        $account->setStatus(AccountStatus::Connected);
        $this->entityManager->flush();
        $http = $this->http();

        try {
            $this->createService($http)->getValidAccessToken($account);
            self::fail('Expected reconnect required exception.');
        } catch (OAuthReconnectRequiredException $exception) {
            self::assertSame('OAUTH_RECONNECT_REQUIRED', $exception->getErrorCode());
        }

        self::assertSame([], $http->requests);
        self::assertSame(AccountStatus::Disconnected, $account->getStatus());
        self::assertSame('OAUTH_RECONNECT_REQUIRED', $account->getLastSyncError());
        self::assertNull($account->getEncryptedAccessToken());
        self::assertNull($account->getEncryptedRefreshToken());
    }

    public function testRefreshTokenDecryptionFailureRequiresReconnectWithoutHttpRequest(): void
    {
        $account = $this->createPersistedAccount();
        $account->setEncryptedAccessToken($this->encryption->encrypt('expired-access-token'));
        $account->setTokenExpiresAt($this->clock->now()->modify('-1 hour'));
        $account->setEncryptedRefreshToken('not-a-valid-encrypted-value');
        $account->setStatus(AccountStatus::Connected);
        $this->entityManager->flush();
        $http = $this->http();

        try {
            $this->createService($http)->getValidAccessToken($account);
            self::fail('Expected reconnect required exception.');
        } catch (OAuthReconnectRequiredException $exception) {
            self::assertSame('OAUTH_RECONNECT_REQUIRED', $exception->getErrorCode());
        }

        self::assertSame([], $http->requests);
        self::assertSame(AccountStatus::Disconnected, $account->getStatus());
        self::assertSame('OAUTH_RECONNECT_REQUIRED', $account->getLastSyncError());
        self::assertNull($account->getEncryptedAccessToken());
        self::assertNull($account->getEncryptedRefreshToken());
    }

    public function testRejectsNonOAuthAccount(): void
    {
        $account = new Account(
            name: 'Password Account',
            emailAddress: 'oauth-password@example.com',
            provider: MailProvider::Gmx,
            imapHost: 'imap.gmx.net',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmx.net',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
            authType: AuthType::Password,
        );

        $this->expectException(OAuthConfigurationException::class);
        $this->createService($this->http())->getValidAccessToken($account);
    }

    public function testReturnsStoredAccessTokenWithoutHttpRequestWhenStillValid(): void
    {
        $account = $this->createPersistedAccount();
        $http = $this->http();
        $service = $this->createService($http);
        $service->storeInitialTokens(
            $account,
            new OAuthTokenSet('valid-access-token', 'refresh-token-value', $this->clock->now()->modify('+1 hour')),
        );

        self::assertSame('valid-access-token', $service->getValidAccessToken($account));
        self::assertSame([], $http->requests);
    }

    public function testRefreshesTokenWithinExpiryLeewayAndStoresEncryptedRotatedTokens(): void
    {
        $account = $this->createPersistedAccount();
        $http = $this->http();
        $logger = new RecordingLogger();
        $service = $this->createService($http, $logger);
        $service->storeInitialTokens(
            $account,
            new OAuthTokenSet('old-access-token', 'old-refresh-token', $this->clock->now()->modify('+30 seconds')),
        );
        $http->queueJson(200, [
            'access_token' => 'new-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'refresh_token' => 'rotated-refresh-token',
        ]);

        $token = $service->getValidAccessToken($account);

        self::assertSame('new-access-token', $token);
        self::assertCount(1, $http->requests);
        $expiresAt = $account->getTokenExpiresAt();
        self::assertNotNull($expiresAt);
        $request = $http->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://oauth2.googleapis.com/token', $request['url']);
        $form = $http->lastRequestForm();
        self::assertSame('refresh_token', $form['grant_type'] ?? null);
        self::assertSame('old-refresh-token', $form['refresh_token'] ?? null);
        self::assertSame('google-client-id', $form['client_id'] ?? null);
        self::assertSame('google-client-secret', $form['client_secret'] ?? null);
        self::assertArrayNotHasKey('code_verifier', $form);

        self::assertSame('new-access-token', $this->encryption->decrypt((string) $account->getEncryptedAccessToken()));
        self::assertSame('rotated-refresh-token', $this->encryption->decrypt((string) $account->getEncryptedRefreshToken()));
        self::assertNotSame('new-access-token', $account->getEncryptedAccessToken());
        self::assertSame(AccountStatus::Connected, $account->getStatus());
        self::assertNull($account->getLastSyncError());
        self::assertSame(0, $account->getTokenRefreshFailureCount());
        self::assertNull($account->getTokenRefreshRetryAt());
        self::assertGreaterThan($this->clock->now()->getTimestamp() + 3500, $expiresAt->getTimestamp());
        self::assertStringNotContainsString('old-refresh-token', $logger->export());
        self::assertStringNotContainsString('new-access-token', $logger->export());
        self::assertStringNotContainsString('rotated-refresh-token', $logger->export());
    }

    public function testRefreshKeepsExistingRefreshTokenWhenResponseOmitsIt(): void
    {
        $account = $this->createPersistedAccount();
        $http = $this->http();
        $service = $this->createService($http);
        $service->storeInitialTokens(
            $account,
            new OAuthTokenSet('old-access-token', 'old-refresh-token', $this->clock->now()->modify('-1 hour')),
        );
        $http->queueJson(200, [
            'access_token' => 'new-access-token',
            'expires_in' => 3600,
        ]);

        self::assertSame('new-access-token', $service->getValidAccessToken($account));
        self::assertSame('old-refresh-token', $this->encryption->decrypt((string) $account->getEncryptedRefreshToken()));
    }

    public function testTransientFailureSetsPersistedBackoffAndRetriesAfterBackoff(): void
    {
        $account = $this->createPersistedAccount();
        $http = $this->http();
        $logger = new RecordingLogger();
        $service = $this->createService($http, $logger);
        $service->storeInitialTokens(
            $account,
            new OAuthTokenSet('old-access-token', 'old-refresh-token', $this->clock->now()->modify('-1 hour')),
        );
        $http->queueJson(503, ['error' => 'temporarily_unavailable', 'error_description' => 'try later token old-refresh-token']);

        $firstRetryAt = $this->clock->now()->modify('+30 seconds');

        try {
            $service->getValidAccessToken($account);
            self::fail('Expected transient failure.');
        } catch (OAuthTransientException $exception) {
            self::assertSame('OAUTH_REFRESH_FAILED', $exception->getErrorCode());
            self::assertNotNull($exception->getRetryAt());
            self::assertSame($firstRetryAt->getTimestamp(), $exception->getRetryAt()->getTimestamp());
        }

        self::assertCount(1, $http->requests);
        self::assertSame(1, $account->getTokenRefreshFailureCount());
        $accountRetryAt = $account->getTokenRefreshRetryAt();
        self::assertNotNull($accountRetryAt);
        self::assertSame($firstRetryAt->getTimestamp(), $accountRetryAt->getTimestamp());
        self::assertSame(AccountStatus::Error, $account->getStatus());
        self::assertSame('OAUTH_REFRESH_FAILED', $account->getLastSyncError());
        $row = $this->connection->fetchAssociative(
            'SELECT token_refresh_failure_count, last_sync_error FROM account WHERE id = ?',
            [$account->getId()->toRfc4122()],
        );
        self::assertIsArray($row);
        self::assertSame(1, $row['token_refresh_failure_count'] ?? null);
        self::assertSame('OAUTH_REFRESH_FAILED', $row['last_sync_error'] ?? null);

        try {
            $service->getValidAccessToken($account);
            self::fail('Expected backoff exception.');
        } catch (OAuthTransientException $exception) {
            self::assertSame('OAUTH_REFRESH_BACKOFF', $exception->getErrorCode());
            $exceptionRetryAt = $exception->getRetryAt();
            self::assertNotNull($exceptionRetryAt);
            self::assertSame($firstRetryAt->getTimestamp(), $exceptionRetryAt->getTimestamp());
        }

        self::assertCount(1, $http->requests);
        self::assertSame(1, $account->getTokenRefreshFailureCount());

        $this->clock->modify('+31 seconds');
        $http->queueThrowable(new \RuntimeException('network down with old-refresh-token'));
        $secondRetryAt = $this->clock->now()->modify('+60 seconds');

        try {
            $service->getValidAccessToken($account);
            self::fail('Expected second transient failure.');
        } catch (OAuthTransientException $exception) {
            self::assertSame('OAUTH_REFRESH_FAILED', $exception->getErrorCode());
            $exceptionRetryAt = $exception->getRetryAt();
            self::assertNotNull($exceptionRetryAt);
            self::assertSame($secondRetryAt->getTimestamp(), $exceptionRetryAt->getTimestamp());
        }

        self::assertCount(2, $http->requests);
        self::assertSame(2, $account->getTokenRefreshFailureCount());
        $accountRetryAt = $account->getTokenRefreshRetryAt();
        self::assertNotNull($accountRetryAt);
        self::assertSame($secondRetryAt->getTimestamp(), $accountRetryAt->getTimestamp());

        $this->clock->modify('+61 seconds');
        $http->queueJson(200, [
            'access_token' => 'recovered-access-token',
            'expires_in' => 3600,
            'refresh_token' => 'rotated-refresh-token',
        ]);

        self::assertSame('recovered-access-token', $service->getValidAccessToken($account));
        self::assertCount(3, $http->requests);
        self::assertSame(0, $account->getTokenRefreshFailureCount());
        self::assertNull($account->getTokenRefreshRetryAt());
        self::assertSame(AccountStatus::Connected, $account->getStatus());
        self::assertNull($account->getLastSyncError());
        self::assertSame('recovered-access-token', $this->encryption->decrypt((string) $account->getEncryptedAccessToken()));
        self::assertSame('rotated-refresh-token', $this->encryption->decrypt((string) $account->getEncryptedRefreshToken()));
        self::assertStringNotContainsString('old-refresh-token', $logger->export());
        self::assertStringNotContainsString('recovered-access-token', $logger->export());
        self::assertStringNotContainsString('try later', $logger->export());
        self::assertStringNotContainsString('network down', $logger->export());
    }

    public function testInvalidGrantDisconnectsAccountAndStopsRetrying(): void
    {
        $account = $this->createPersistedAccount();
        $http = $this->http();
        $logger = new RecordingLogger();
        $service = $this->createService($http, $logger);
        $service->storeInitialTokens(
            $account,
            new OAuthTokenSet('old-access-token', 'old-refresh-token', $this->clock->now()->modify('-1 hour')),
        );
        $http->queueJson(400, [
            'error' => 'invalid_grant',
            'error_description' => 'Token has been expired or revoked for old-refresh-token',
        ]);

        try {
            $service->getValidAccessToken($account);
            self::fail('Expected reconnect required exception.');
        } catch (OAuthReconnectRequiredException $exception) {
            self::assertSame('OAUTH_RECONNECT_REQUIRED', $exception->getErrorCode());
            self::assertStringNotContainsString('old-refresh-token', $exception->getMessage());
            self::assertStringNotContainsString('revoked', $exception->getMessage());
        }

        self::assertCount(1, $http->requests);
        self::assertSame(AccountStatus::Disconnected, $account->getStatus());
        self::assertSame('OAUTH_RECONNECT_REQUIRED', $account->getLastSyncError());
        self::assertNull($account->getEncryptedAccessToken());
        self::assertNull($account->getEncryptedRefreshToken());
        self::assertNull($account->getTokenExpiresAt());
        self::assertSame(0, $account->getTokenRefreshFailureCount());
        self::assertNull($account->getTokenRefreshRetryAt());

        $row = $this->connection->fetchAssociative(
            'SELECT encrypted_access_token, encrypted_refresh_token, last_sync_error, status FROM account WHERE id = ?',
            [$account->getId()->toRfc4122()],
        );
        self::assertIsArray($row);
        self::assertArrayHasKey('encrypted_access_token', $row);
        self::assertArrayHasKey('encrypted_refresh_token', $row);
        self::assertNull($row['encrypted_access_token']);
        self::assertNull($row['encrypted_refresh_token']);
        self::assertSame('OAUTH_RECONNECT_REQUIRED', $row['last_sync_error'] ?? null);
        self::assertSame('disconnected', $row['status'] ?? null);

        try {
            $service->getValidAccessToken($account);
            self::fail('Expected reconnect required exception.');
        } catch (OAuthReconnectRequiredException $exception) {
            self::assertSame('OAUTH_RECONNECT_REQUIRED', $exception->getErrorCode());
        }

        self::assertCount(1, $http->requests);
        self::assertStringNotContainsString('old-refresh-token', $logger->export());
        self::assertStringNotContainsString('old-access-token', $logger->export());
        self::assertStringNotContainsString('revoked', $logger->export());
        self::assertStringNotContainsString('invalid_grant', $logger->export());
        self::assertStringNotContainsString('google-client-secret', $logger->export());
    }

    public function testDecryptionFailureRequiresReconnectWithoutHttpRequest(): void
    {
        $account = $this->createPersistedAccount();
        $account->setEncryptedAccessToken('not-a-valid-encrypted-value');
        $account->setEncryptedRefreshToken($this->encryption->encrypt('old-refresh-token'));
        $this->entityManager->flush();
        $http = $this->http();

        try {
            $this->createService($http)->getValidAccessToken($account);
            self::fail('Expected reconnect required exception.');
        } catch (OAuthReconnectRequiredException $exception) {
            self::assertSame('OAUTH_RECONNECT_REQUIRED', $exception->getErrorCode());
        }

        self::assertSame([], $http->requests);
        self::assertSame(AccountStatus::Disconnected, $account->getStatus());
        self::assertSame('OAUTH_RECONNECT_REQUIRED', $account->getLastSyncError());
        self::assertNull($account->getEncryptedAccessToken());
        self::assertNull($account->getEncryptedRefreshToken());
    }

    public function testCompetingRefreshLockPreventsParallelHttpRequest(): void
    {
        $account = $this->createPersistedAccount();
        $http = $this->http();
        $service = $this->createService($http);
        $service->storeInitialTokens(
            $account,
            new OAuthTokenSet('old-access-token', 'old-refresh-token', $this->clock->now()->modify('-1 hour')),
        );
        $heldLock = $this->refreshLock->acquire($account->getId()->toRfc4122(), 0.0);
        self::assertNotNull($heldLock);

        try {
            try {
                $service->getValidAccessToken($account);
                self::fail('Expected refresh-in-progress exception.');
            } catch (OAuthTransientException $exception) {
                self::assertSame('OAUTH_REFRESH_IN_PROGRESS', $exception->getErrorCode());
            }
        } finally {
            $heldLock->release();
        }

        self::assertSame([], $http->requests);
        self::assertSame(AccountStatus::Connected, $account->getStatus());

        $http->queueJson(200, [
            'access_token' => 'new-access-token',
            'expires_in' => 3600,
        ]);

        self::assertSame('new-access-token', $service->getValidAccessToken($account));
        self::assertCount(1, $http->requests);
    }

    public function testDoubleCheckAfterLockUsesFreshDatabaseTokenWithoutHttpRequest(): void
    {
        $account = $this->createPersistedAccount();
        $http = $this->http();
        $service = $this->createService($http);
        $service->storeInitialTokens(
            $account,
            new OAuthTokenSet('stale-access-token', 'old-refresh-token', $this->clock->now()->modify('-1 hour')),
        );
        $freshExpiresAt = $this->clock->now()->modify('+1 hour');
        $this->connection->executeStatement(
            'UPDATE account SET encrypted_access_token = ?, token_expires_at = ?, token_refresh_failure_count = 0, token_refresh_retry_at = NULL, status = ?, last_sync_error = NULL WHERE id = ?',
            [
                $this->encryption->encrypt('fresh-access-token'),
                $freshExpiresAt->format('Y-m-d H:i:s'),
                AccountStatus::Connected->value,
                $account->getId()->toRfc4122(),
            ],
        );

        $token = $service->getValidAccessToken($account);

        self::assertSame('fresh-access-token', $token);
        self::assertSame([], $http->requests);
        self::assertSame('fresh-access-token', $this->encryption->decrypt((string) $account->getEncryptedAccessToken()));
        self::assertSame(AccountStatus::Connected, $account->getStatus());
    }

    private function createService(RecordingHttpClient $http, ?RecordingLogger $logger = null, float $lockWaitSeconds = 0.0): OAuthTokenService
    {
        return new OAuthTokenService(
            $this->configs,
            new OAuthClientFactory($http, 15.0),
            $this->encryption,
            $this->entityManager,
            $this->refreshLock,
            $this->clock,
            $logger ?? new RecordingLogger(),
            $lockWaitSeconds,
        );
    }

    private function http(): RecordingHttpClient
    {
        return new RecordingHttpClient();
    }

    private function createPersistedAccount(string $emailAddress = 'oauth-test@example.com'): Account
    {
        $account = new Account(
            name: 'OAuth Test',
            emailAddress: $emailAddress,
            provider: MailProvider::Gmail,
            imapHost: 'imap.gmail.com',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmail.com',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
            authType: AuthType::OAuth2,
        );
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    private function cleanupDatabase(): void
    {
        $this->connection->executeStatement('DELETE FROM attachment');
        $this->connection->executeStatement('DELETE FROM message');
        $this->connection->executeStatement('DELETE FROM folder');
        $this->connection->executeStatement('DELETE FROM account');
    }
}
