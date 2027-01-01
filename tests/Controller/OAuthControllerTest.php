<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Account;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use App\Repository\AccountRepository;
use App\Service\Crypto\EncryptionService;
use App\Service\OAuth\OAuthClientFactory;
use App\Tests\Support\RecordingHttpClient;
use App\Tests\Support\TwoFactorTestUser;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class OAuthControllerTest extends WebTestCase
{
    private RecordingHttpClient $http;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new RecordingHttpClient();
    }

    protected function tearDown(): void
    {
        try {
            $this->cleanupDatabase();
        } catch (\Throwable) {
            // Kernel may already be shut down; the next test cleans up in setUp.
        }

        parent::tearDown();
    }

    public function testGuestCallbackIsRedirectedToLogin(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->cleanupDatabase();

        $client->request('GET', '/oauth/callback/google?state=test&code=test');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testUnknownProviderCallbackReturnsNotFound(): void
    {
        $client = $this->createAuthenticatedClient();

        $client->request('GET', '/oauth/callback/unknown');

        self::assertResponseStatusCodeSame(404);
    }

    public function testConnectAndCallbackStoreEncryptedTokensAndReconnectPreservesRefreshToken(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createPersistedOAuthAccount();
        $id = $account->getId()->toRfc4122();

        $state = $this->startConnect($client, $id);
        $this->http->queueJson(200, [
            'access_token' => 'oauth-access-token-1',
            'refresh_token' => 'oauth-refresh-token-1',
            'expires_in' => 3600,
            'token_type' => 'Bearer',
            'scope' => 'https://mail.google.com/',
        ]);

        $this->sendCallback($client, 'google', $state, 'test-code');
        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('wurde verbunden.', (string) $crawler->filter('[role="status"]')->text());

        self::assertCount(1, $this->http->requests);
        $request = $this->http->requests[0];
        self::assertSame('https://oauth2.googleapis.com/token', $request['url']);
        self::assertSame('authorization_code', $this->http->lastRequestForm()['grant_type'] ?? null);
        self::assertSame('test-code', $this->http->lastRequestForm()['code'] ?? null);
        self::assertNotEmpty($this->http->lastRequestForm()['code_verifier'] ?? null);

        $reloaded = $this->reloadAccount($id);
        self::assertSame(AuthType::OAuth2, $reloaded->getAuthType());
        self::assertSame(MailProvider::Gmail, $reloaded->getProvider());
        self::assertSame(AccountStatus::Connected, $reloaded->getStatus());
        self::assertNull($reloaded->getLastSyncError());
        self::assertNotNull($reloaded->getEncryptedAccessToken());
        self::assertNotNull($reloaded->getEncryptedRefreshToken());
        self::assertSame('oauth-access-token-1', $this->encryption()->decrypt((string) $reloaded->getEncryptedAccessToken()));
        self::assertSame('oauth-refresh-token-1', $this->encryption()->decrypt((string) $reloaded->getEncryptedRefreshToken()));

        $row = $this->connection()->fetchAssociative(
            'SELECT encrypted_access_token, encrypted_refresh_token FROM account WHERE id = ?',
            [$id],
        );
        self::assertIsArray($row);
        self::assertStringNotContainsString('oauth-access-token-1', (string) json_encode($row));
        self::assertStringNotContainsString('oauth-refresh-token-1', (string) json_encode($row));
        self::assertStringNotContainsString('oauth-access-token-1', (string) $client->getResponse()->getContent());

        $this->http->queueJson(200, [
            'access_token' => 'oauth-access-token-2',
            'expires_in' => 3600,
            'token_type' => 'Bearer',
            'scope' => 'https://mail.google.com/',
        ]);
        $state = $this->startConnect($client, $id);

        $crawler = $client->request('GET', '/accounts');
        self::assertStringContainsString('Erneut verbinden', (string) $crawler->filter('main')->text());
        self::assertStringContainsString('Trennen', (string) $crawler->filter('main')->text());

        $this->sendCallback($client, 'google', $state, 'test-code-2');
        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('wurde verbunden.', (string) $crawler->filter('[role="status"]')->text());

        $reconnected = $this->reloadAccount($id);
        self::assertSame('oauth-access-token-2', $this->encryption()->decrypt((string) $reconnected->getEncryptedAccessToken()));
        self::assertSame('oauth-refresh-token-1', $this->encryption()->decrypt((string) $reconnected->getEncryptedRefreshToken()));
    }

    public function testDisconnectClearsTokensAndReturnsAccountToDisconnected(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createPersistedOAuthAccount();
        $id = $account->getId()->toRfc4122();
        $state = $this->startConnect($client, $id);
        $this->http->queueJson(200, [
            'access_token' => 'oauth-access-token',
            'refresh_token' => 'oauth-refresh-token',
            'expires_in' => 3600,
            'scope' => 'https://mail.google.com/',
        ]);
        $this->sendCallback($client, 'google', $state, 'test-code');
        $crawler = $client->followRedirect();
        $token = $crawler->filter('form[action="/accounts/'.$id.'/oauth/disconnect"] input[name="_csrf_token"]')->attr('value');
        self::assertIsString($token);

        $client->request('POST', '/accounts/'.$id.'/oauth/disconnect', ['_csrf_token' => $token]);
        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('wurde getrennt.', (string) $crawler->filter('[role="status"]')->text());

        $reloaded = $this->reloadAccount($id);
        self::assertNull($reloaded->getEncryptedAccessToken());
        self::assertNull($reloaded->getEncryptedRefreshToken());
        self::assertNull($reloaded->getTokenExpiresAt());
        self::assertSame(AccountStatus::Disconnected, $reloaded->getStatus());
        self::assertNull($reloaded->getLastSyncError());
        self::assertSame(AuthType::OAuth2, $reloaded->getAuthType());

        $crawler = $client->request('GET', '/accounts');
        self::assertStringContainsString('Verbinden', (string) $crawler->filter('main')->text());
        self::assertStringNotContainsString('Trennen', (string) $crawler->filter('main')->text());

        $this->http->queueJson(200, [
            'access_token' => 'oauth-access-token-reconnected',
            'refresh_token' => 'oauth-refresh-token-reconnected',
            'expires_in' => 3600,
            'scope' => 'https://mail.google.com/',
        ]);
        $state = $this->startConnect($client, $id);
        $this->sendCallback($client, 'google', $state, 'reconnect-code');
        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('wurde verbunden.', (string) $crawler->filter('[role="status"]')->text());

        $reconnected = $this->reloadAccount($id);
        self::assertSame('oauth-access-token-reconnected', $this->encryption()->decrypt((string) $reconnected->getEncryptedAccessToken()));
        self::assertSame('oauth-refresh-token-reconnected', $this->encryption()->decrypt((string) $reconnected->getEncryptedRefreshToken()));
        self::assertSame(AccountStatus::Connected, $reconnected->getStatus());
    }

    public function testAuthorizationDeniedAndReplayAreHandledGenerically(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createPersistedOAuthAccount();
        $id = $account->getId()->toRfc4122();
        $state = $this->startConnect($client, $id);

        $client->request('GET', '/oauth/callback/google?'.http_build_query([
            'state' => $state,
            'error' => 'access_denied',
        ]));
        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Der Zugriff wurde beim Anbieter verweigert.', (string) $crawler->filter('[role="alert"]')->text());
        self::assertSame([], $this->http->requests);

        $client->request('GET', '/oauth/callback/google?'.http_build_query([
            'state' => $state,
            'code' => 'replayed-code',
        ]));
        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('ungültig oder abgelaufen', (string) $crawler->filter('[role="alert"]')->text());
        self::assertSame([], $this->http->requests);
        self::assertFalse($this->reloadAccount($id)->hasOAuthTokens());
    }

    public function testMissingScopeIsReportedAndNoTokensAreStored(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createPersistedOAuthAccount();
        $id = $account->getId()->toRfc4122();
        $state = $this->startConnect($client, $id);
        $this->http->queueJson(200, [
            'access_token' => 'oauth-access-token',
            'refresh_token' => 'oauth-refresh-token',
            'expires_in' => 3600,
            'scope' => 'https://www.googleapis.com/auth/gmail.readonly',
        ]);

        $this->sendCallback($client, 'google', $state, 'test-code');
        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Nicht alle erforderlichen Berechtigungen wurden erteilt.', (string) $crawler->filter('[role="alert"]')->text());
        self::assertFalse($this->reloadAccount($id)->hasOAuthTokens());
        self::assertCount(1, $this->http->requests);
    }

    public function testAccountMismatchCallbackDoesNotStoreTokens(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createPersistedOAuthAccount();
        $id = $account->getId()->toRfc4122();
        $state = $this->startConnect($client, $id);
        $entityManager = $this->entityManager();
        $entityManager->clear();
        $changed = $entityManager->find(Account::class, $account->getId());
        self::assertNotNull($changed);
        $changed->setAuthType(AuthType::Password);
        $entityManager->flush();
        $this->http->queueJson(200, [
            'access_token' => 'oauth-access-token',
            'refresh_token' => 'oauth-refresh-token',
            'expires_in' => 3600,
            'scope' => 'https://mail.google.com/',
        ]);

        $this->sendCallback($client, 'google', $state, 'test-code');
        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('OAuth2-Zuordnung zu diesem Konto ist ungültig.', (string) $crawler->filter('[role="alert"]')->text());
        self::assertCount(1, $this->http->requests);
        self::assertFalse($this->reloadAccount($id)->hasOAuthTokens());
    }

    public function testCreateOAuthAccountViaFormThenConnect(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/accounts/new');
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('input[name="account_form[_token]"]')->attr('value');
        self::assertIsString($token);

        $client->request('POST', '/accounts/new', [
            'account_form' => [
                'name' => 'Form Gmail',
                'emailAddress' => 'form-oauth@gmail.com',
                'authType' => 'oauth2',
                'provider' => 'gmail',
                'imapHost' => 'imap.gmail.com',
                'imapPort' => '993',
                'imapTlsMode' => 'implicit',
                'smtpHost' => 'smtp.gmail.com',
                'smtpPort' => '587',
                'smtpTlsMode' => 'starttls',
                'password' => '',
                '_token' => $token,
            ],
        ]);
        self::assertResponseRedirects('/accounts');
        $client->followRedirect();

        $account = $this->accountRepository()->findOneBy(['emailAddress' => 'form-oauth@gmail.com']);
        self::assertNotNull($account);
        self::assertSame(AuthType::OAuth2, $account->getAuthType());
        $id = $account->getId()->toRfc4122();

        $state = $this->startConnect($client, $id);
        $this->http->queueJson(200, [
            'access_token' => 'form-access-token',
            'refresh_token' => 'form-refresh-token',
            'expires_in' => 3600,
            'scope' => 'https://mail.google.com/',
        ]);
        $this->sendCallback($client, 'google', $state, 'form-code');
        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('wurde verbunden.', (string) $crawler->filter('[role="status"]')->text());

        $reloaded = $this->reloadAccount($id);
        self::assertSame(AccountStatus::Connected, $reloaded->getStatus());
        self::assertSame('form-access-token', $this->encryption()->decrypt((string) $reloaded->getEncryptedAccessToken()));
        self::assertSame('form-refresh-token', $this->encryption()->decrypt((string) $reloaded->getEncryptedRefreshToken()));
    }

    public function testCallbackIsRateLimited(): void
    {
        $client = $this->createAuthenticatedClient();

        for ($attempt = 0; $attempt < 20; ++$attempt) {
            $client->request('GET', '/oauth/callback/google?state=invalid&code=code');
            self::assertResponseRedirects('/accounts');
            $client->followRedirect();
        }

        $client->request('GET', '/oauth/callback/google?state=invalid&code=code');
        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Zu viele Anfragen.', (string) $crawler->filter('[role="alert"]')->text());
    }

    private function startConnect(KernelBrowser $client, string $accountId): string
    {
        $crawler = $client->request('GET', '/accounts');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action="/accounts/'.$accountId.'/oauth/connect"]');
        self::assertCount(1, $form);
        $token = $form->filter('input[name="_csrf_token"]')->attr('value');
        self::assertIsString($token);

        $crawler = $client->request('POST', '/accounts/'.$accountId.'/oauth/connect', ['_csrf_token' => $token]);
        self::assertResponseRedirects();
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
        $query = parse_url($location, \PHP_URL_QUERY);
        self::assertIsString($query);
        $parsed = [];
        parse_str($query, $parsed);
        $state = $parsed['state'] ?? null;
        self::assertIsString($state);
        self::assertSame('http://localhost/oauth/callback/google', $parsed['redirect_uri'] ?? null);
        self::assertSame('test-google-client-id', $parsed['client_id'] ?? null);
        self::assertSame('S256', $parsed['code_challenge_method'] ?? null);

        return $state;
    }

    private function sendCallback(KernelBrowser $client, string $provider, string $state, string $code): void
    {
        $client->request('GET', '/oauth/callback/'.$provider.'?'.http_build_query([
            'state' => $state,
            'code' => $code,
        ]));
    }

    private function createAuthenticatedClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->cleanupDatabase();
        $entityManager = $this->entityManager();
        $user = TwoFactorTestUser::enable(new User('admin@example.com', 'unused'));
        $entityManager->persist($user);
        $entityManager->flush();
        $client->loginUser($user);
        self::getContainer()->set(OAuthClientFactory::class, new OAuthClientFactory($this->http, 15.0));

        return $client;
    }

    private function createPersistedOAuthAccount(): Account
    {
        $account = new Account(
            name: 'OAuth Gmail',
            emailAddress: 'oauth@example.com',
            provider: MailProvider::Gmail,
            imapHost: 'imap.gmail.com',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmail.com',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
            authType: AuthType::OAuth2,
        );
        $this->entityManager()->persist($account);
        $this->entityManager()->flush();

        return $account;
    }

    private function reloadAccount(string $id): Account
    {
        $entityManager = $this->entityManager();
        $entityManager->clear();
        $account = $this->accountRepository()->findOneById($id);
        self::assertNotNull($account);

        return $account;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function accountRepository(): AccountRepository
    {
        $repository = self::getContainer()->get(AccountRepository::class);
        self::assertInstanceOf(AccountRepository::class, $repository);

        return $repository;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private function encryption(): EncryptionService
    {
        $encryption = self::getContainer()->get(EncryptionService::class);
        self::assertInstanceOf(EncryptionService::class, $encryption);

        return $encryption;
    }

    private function cleanupDatabase(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM attachment');
        $connection->executeStatement('DELETE FROM message');
        $connection->executeStatement('DELETE FROM folder');
        $connection->executeStatement('DELETE FROM account');
        $connection->executeStatement('DELETE FROM messenger_messages');
        $connection->executeStatement('DELETE FROM app_user');
        $rateLimiterPool = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterPool);
        $rateLimiterPool->clear();
    }
}
