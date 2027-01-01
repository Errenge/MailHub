<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\TwoFactorController;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\TwoFactorService;
use App\Service\Crypto\EncryptionService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class TwoFactorControllerTest extends WebTestCase
{
    private const PASSWORD = 'correct-horse-battery';
    private const TOTP_SECRET = 'JBSWY3DPEHPK3PXP';

    public function testFirstLoginForcesMandatorySetupAndIssuesBackupCodesOnce(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $user = $this->createUser('admin@example.com', self::PASSWORD);

        $this->loginWithPassword($client, 'admin@example.com', self::PASSWORD, '/2fa/setup');

        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Zwei-Faktor-Authentifizierung einrichten');
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        $qrSource = (string) $crawler->filter('img')->attr('src');
        self::assertStringStartsWith('data:image/svg+xml;base64,', $qrSource);
        $manualSecret = (string) $crawler->filter('code')->text();
        $secret = preg_replace('/\s+/', '', $manualSecret) ?? '';
        self::assertNotSame('', $secret);

        // The setup gate blocks mail data and keeps the setup flow reachable.
        $client->request('GET', '/');
        self::assertResponseRedirects('/2fa/setup');
        $client->request('GET', '/accounts');
        self::assertResponseRedirects('/2fa/setup');
        $client->request('GET', '/health');
        self::assertResponseIsSuccessful();

        $client->request('POST', '/2fa/setup/confirm', [
            '_auth_code' => $this->totpCode($secret),
            '_csrf_token' => 'invalid-csrf-token',
        ]);
        self::assertResponseStatusCodeSame(403);

        $confirmCrawler = $client->request('GET', '/2fa/setup');
        $confirmCsrf = $this->csrfFromForm($confirmCrawler, '/2fa/setup/confirm');
        $client->request('POST', '/2fa/setup/confirm', [
            '_auth_code' => $this->wrongCode($secret),
            '_csrf_token' => $confirmCsrf,
        ]);
        self::assertResponseRedirects('/2fa/setup');
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Der Bestätigungscode ist ungültig.');

        $this->entityManager()->clear();
        $reloaded = $this->users()->findOneByEmail('admin@example.com');
        self::assertNotNull($reloaded);
        self::assertFalse($reloaded->isTwoFactorEnabled());
        $client->request('GET', '/');
        self::assertResponseRedirects('/2fa/setup');

        $confirmCrawler = $client->request('GET', '/2fa/setup');
        $confirmCsrf = $this->csrfFromForm($confirmCrawler, '/2fa/setup/confirm');
        $client->request('POST', '/2fa/setup/confirm', [
            '_auth_code' => $this->totpCode($secret),
            '_csrf_token' => $confirmCsrf,
        ]);
        self::assertResponseRedirects('/2fa/setup/backup-codes');
        $storedBackupCodes = $client->getRequest()->getSession()->get(TwoFactorController::SESSION_BACKUP_CODES);
        self::assertIsString($storedBackupCodes);
        $decryptedCodes = json_decode($this->encryption()->decrypt($storedBackupCodes), true);
        self::assertIsArray($decryptedCodes);
        self::assertCount(10, $decryptedCodes);
        foreach ($decryptedCodes as $decryptedCode) {
            self::assertIsString($decryptedCode);
            self::assertStringNotContainsString($decryptedCode, $storedBackupCodes);
        }

        $backupCrawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Backup-Codes speichern');
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        $codes = $backupCrawler->filter('main ul li')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertCount(10, $codes);
        self::assertCount(10, array_unique($codes));
        self::assertSame($decryptedCodes, $codes);

        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/^[A-Z2-9]{5}-[A-Z2-9]{5}$/', $code);
        }

        $this->entityManager()->clear();
        $enabledUser = $this->users()->findOneByEmail('admin@example.com');
        self::assertNotNull($enabledUser);
        self::assertTrue($enabledUser->isTwoFactorEnabled());
        self::assertSame($user->getId()->toRfc4122(), $enabledUser->getId()->toRfc4122());
        self::assertSame($secret, $enabledUser->getDecryptedTotpSecret());

        $raw = $this->connection()->fetchAssociative(
            'SELECT encrypted_totp_secret, backup_codes FROM app_user WHERE id = :id',
            ['id' => $enabledUser->getId()->toRfc4122()],
        );
        self::assertIsArray($raw);
        self::assertIsString($raw['encrypted_totp_secret']);
        self::assertNotSame($secret, $raw['encrypted_totp_secret']);
        self::assertSame($secret, $this->encryption()->decrypt($raw['encrypted_totp_secret']));
        self::assertIsString($raw['backup_codes']);
        $hashes = json_decode($raw['backup_codes'], true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($hashes);
        self::assertCount(10, $hashes);
        foreach ($codes as $code) {
            self::assertStringNotContainsString($code, $raw['backup_codes']);
        }

        // Backup codes are shown only once.
        $client->request('GET', '/2fa/setup/backup-codes');
        self::assertResponseRedirects('/');
        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Posteingang');
    }

    public function testTwoFactorLoginHandlesWrongCodeBackupCodeReplayAndLogout(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD, twoFactorEnabled: true);

        $this->loginWithPassword($client, 'admin@example.com', self::PASSWORD, '/2fa');
        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Zwei-Faktor-Anmeldung');

        // A pending 2FA login cannot access mail data or the login page.
        $client->request('GET', '/');
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
        $client->request('GET', '/login');
        self::assertResponseRedirects('/2fa');

        $twoFactorCrawler = $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Zwei-Faktor-Anmeldung');
        $csrf = $this->csrfFromForm($twoFactorCrawler, '/2fa_check');

        $client->request('POST', '/2fa_check', [
            '_auth_code' => $this->wrongCode(self::TOTP_SECRET),
            '_csrf_token' => $csrf,
        ]);
        self::assertResponseRedirects('/2fa');
        $failedCrawler = $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Der Bestätigungscode ist ungültig.');
        $csrf = $this->csrfFromForm($failedCrawler, '/2fa_check');

        $validCode = $this->totpCode(self::TOTP_SECRET);
        $client->request('POST', '/2fa_check', [
            '_auth_code' => $validCode,
            '_csrf_token' => $csrf,
        ]);
        self::assertResponseRedirects('/');
        $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Posteingang');

        $this->logout($client);

        // Reusing the same TOTP code during a new login is rejected.
        $this->loginWithPassword($client, 'admin@example.com', self::PASSWORD, '/2fa');
        $reuseCrawler = $client->followRedirect();
        $csrf = $this->csrfFromForm($reuseCrawler, '/2fa_check');
        $client->request('POST', '/2fa_check', [
            '_auth_code' => $validCode,
            '_csrf_token' => $csrf,
        ]);
        self::assertResponseRedirects('/2fa');
        $reuseFailedCrawler = $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Dieser Bestätigungscode wurde bereits verwendet.');
        $csrf = $this->csrfFromForm($reuseFailedCrawler, '/2fa_check');

        // Backup codes work case-insensitively with formatting and are single use.
        $client->request('POST', '/2fa_check', [
            '_auth_code' => 'backup-code-1',
            '_csrf_token' => $csrf,
        ]);
        self::assertResponseRedirects('/');
        $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Posteingang');

        $this->logout($client);

        $this->loginWithPassword($client, 'admin@example.com', self::PASSWORD, '/2fa');
        $reuseBackupCrawler = $client->followRedirect();
        $csrf = $this->csrfFromForm($reuseBackupCrawler, '/2fa_check');
        $client->request('POST', '/2fa_check', [
            '_auth_code' => 'BACKUPCODE1',
            '_csrf_token' => $csrf,
        ]);
        self::assertResponseRedirects('/2fa');
        $secondBackupFailedCrawler = $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Der Bestätigungscode ist ungültig.');
        $csrf = $this->csrfFromForm($secondBackupFailedCrawler, '/2fa_check');

        $client->request('POST', '/2fa_check', [
            '_auth_code' => 'BACKUPCODE2',
            '_csrf_token' => $csrf,
        ]);
        self::assertResponseRedirects('/');
        $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Posteingang');
    }

    public function testSetupConfirmationCodeCannotBeReusedForLogin(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD);

        $this->loginWithPassword($client, 'admin@example.com', self::PASSWORD, '/2fa/setup');
        $crawler = $client->followRedirect();
        $secret = preg_replace('/\s+/', '', (string) $crawler->filter('code')->text()) ?? '';
        if ('' === $secret) {
            self::fail('Setup secret was not rendered.');
        }
        $csrf = $this->csrfFromForm($crawler, '/2fa/setup/confirm');
        $setupCode = $this->totpCode($secret);

        $client->request('POST', '/2fa/setup/confirm', [
            '_auth_code' => $setupCode,
            '_csrf_token' => $csrf,
        ]);
        self::assertResponseRedirects('/2fa/setup/backup-codes');
        $client->followRedirect();
        $this->logout($client);

        $this->loginWithPassword($client, 'admin@example.com', self::PASSWORD, '/2fa');
        $twoFactorCrawler = $client->followRedirect();
        $authCsrf = $this->csrfFromForm($twoFactorCrawler, '/2fa_check');
        $client->request('POST', '/2fa_check', [
            '_auth_code' => $setupCode,
            '_csrf_token' => $authCsrf,
        ]);
        self::assertResponseRedirects('/2fa');
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Dieser Bestätigungscode wurde bereits verwendet.');
        $client->request('GET', '/');
        self::assertResponseRedirects();
    }

    public function testPendingTwoFactorTokenCannotAccessSetupOrBackupCodePages(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD, twoFactorEnabled: true);

        $this->loginWithPassword($client, 'admin@example.com', self::PASSWORD, '/2fa');

        $client->request('GET', '/2fa/setup');
        self::assertResponseRedirects('/2fa');
        $client->request('GET', '/2fa/setup/backup-codes');
        self::assertResponseRedirects('/2fa');
    }

    public function testUserCanAbortPendingTwoFactorLogin(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD, twoFactorEnabled: true);

        $this->loginWithPassword($client, 'admin@example.com', self::PASSWORD, '/2fa');
        $crawler = $client->followRedirect();
        $logoutToken = $crawler->filter('form[action="/logout"] input[name="_csrf_token"]')->attr('value');
        self::assertIsString($logoutToken);

        $client->request('POST', '/logout', ['_csrf_token' => $logoutToken]);
        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Anmelden');

        $client->request('GET', '/');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testAnonymousLogoutRedirectsToLogin(): void
    {
        $client = $this->createClientAndCleanDatabase();

        $client->request('POST', '/logout');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testTwoFactorLoginIsRateLimitedAfterFiveInvalidCodes(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD, twoFactorEnabled: true);

        $this->loginWithPassword($client, 'admin@example.com', self::PASSWORD, '/2fa');
        $crawler = $client->followRedirect();
        $csrf = $this->csrfFromForm($crawler, '/2fa_check');

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $client->request('POST', '/2fa_check', [
                '_auth_code' => $this->wrongCode(self::TOTP_SECRET),
                '_csrf_token' => $csrf,
            ]);
            self::assertResponseRedirects('/2fa');
        }

        $client->request('POST', '/2fa_check', [
            '_auth_code' => $this->totpCode(self::TOTP_SECRET),
            '_csrf_token' => $csrf,
        ]);
        self::assertResponseRedirects('/2fa');
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Zu viele fehlgeschlagene Anmeldeversuche');

        $client->request('GET', '/');
        self::assertResponseRedirects();
    }

    public function testSetupConfirmationIsRateLimited(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD);

        $this->loginWithPassword($client, 'admin@example.com', self::PASSWORD, '/2fa/setup');
        $crawler = $client->followRedirect();
        $secret = preg_replace('/\s+/', '', (string) $crawler->filter('code')->text()) ?? '';
        $csrf = $this->csrfFromForm($crawler, '/2fa/setup/confirm');

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $client->request('POST', '/2fa/setup/confirm', [
                '_auth_code' => $this->wrongCode($secret),
                '_csrf_token' => $csrf,
            ]);
            self::assertResponseRedirects('/2fa/setup');
            $client->followRedirect();
            self::assertSelectorTextContains('[role="alert"]', 'Der Bestätigungscode ist ungültig.');
        }

        $client->request('POST', '/2fa/setup/confirm', [
            '_auth_code' => $this->totpCode($secret),
            '_csrf_token' => $csrf,
        ]);
        self::assertResponseRedirects('/2fa/setup');
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Zu viele Versuche');

        $this->entityManager()->clear();
        $user = $this->users()->findOneByEmail('admin@example.com');
        self::assertNotNull($user);
        self::assertFalse($user->isTwoFactorEnabled());
    }

    public function testResetForcesSetupAgainOnNextLogin(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD, twoFactorEnabled: true);

        $this->entityManager()->clear();
        $user = $this->users()->findOneByEmail('admin@example.com');
        self::assertNotNull($user);
        $twoFactor = self::getContainer()->get(TwoFactorService::class);
        self::assertInstanceOf(TwoFactorService::class, $twoFactor);
        $twoFactor->reset($user);

        $this->loginWithPassword($client, 'admin@example.com', self::PASSWORD, '/2fa/setup');
        $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Zwei-Faktor-Authentifizierung einrichten');
    }

    public function testResetInvalidatesExistingAuthenticatedSession(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD, twoFactorEnabled: true);

        $this->loginWithPassword($client, 'admin@example.com', self::PASSWORD, '/2fa');
        $crawler = $client->followRedirect();
        $csrf = $this->csrfFromForm($crawler, '/2fa_check');
        $client->request('POST', '/2fa_check', [
            '_auth_code' => $this->totpCode(self::TOTP_SECRET),
            '_csrf_token' => $csrf,
        ]);
        self::assertResponseRedirects('/');
        $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Posteingang');

        $this->entityManager()->clear();
        $user = $this->users()->findOneByEmail('admin@example.com');
        self::assertNotNull($user);
        $twoFactor = self::getContainer()->get(TwoFactorService::class);
        self::assertInstanceOf(TwoFactorService::class, $twoFactor);
        $twoFactor->reset($user);

        $client->request('GET', '/');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testAuthenticatedUserWithoutTwoFactorIsBlockedWithoutSessionFlag(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $user = $this->createUser('admin@example.com', self::PASSWORD);
        $client->loginUser($user);

        $client->request('GET', '/');
        self::assertResponseRedirects('/2fa/setup');
        $client->request('GET', '/accounts');
        self::assertResponseRedirects('/2fa/setup');
        $client->request('GET', '/health');
        self::assertResponseIsSuccessful();
    }

    public function testSetupRoutesRedirectHomeWhenTwoFactorIsAlreadyEnabled(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $user = $this->createUser('admin@example.com', self::PASSWORD, twoFactorEnabled: true);
        $client->loginUser($user);

        $client->request('GET', '/2fa/setup');
        self::assertResponseRedirects('/');
        $client->request('GET', '/2fa/setup/backup-codes');
        self::assertResponseRedirects('/');
    }

    private function createClientAndCleanDatabase(): KernelBrowser
    {
        $client = self::createClient();
        $this->connection()->executeStatement('DELETE FROM app_user');

        foreach (['cache.rate_limiter', 'cache.two_factor_code_reuse'] as $poolId) {
            $pool = self::getContainer()->get($poolId);
            self::assertInstanceOf(CacheItemPoolInterface::class, $pool);
            $pool->clear();
        }

        return $client;
    }

    private function createUser(string $email, string $password, bool $twoFactorEnabled = false): User
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $passwordHasher = $container->get(UserPasswordHasherInterface::class);
        $encryption = $container->get(EncryptionService::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        self::assertInstanceOf(UserPasswordHasherInterface::class, $passwordHasher);
        self::assertInstanceOf(EncryptionService::class, $encryption);

        $user = new User($email);
        $user->setPasswordHash($passwordHasher->hashPassword($user, $password));

        if ($twoFactorEnabled) {
            $user->setEncryptedTotpSecret($encryption->encrypt(self::TOTP_SECRET));
            $user->setDecryptedTotpSecret(self::TOTP_SECRET);
            $user->enableTwoFactor(
                new \DateTimeImmutable(),
                [
                    password_hash('BACKUPCODE1', \PASSWORD_BCRYPT, ['cost' => 4]),
                    password_hash('BACKUPCODE2', \PASSWORD_BCRYPT, ['cost' => 4]),
                ],
            );
        }

        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }

    private function loginWithPassword(KernelBrowser $client, string $email, string $password, string $expectedLocation): void
    {
        $crawler = $client->request('GET', '/login');
        $csrf = $crawler->filter('form input[name="_csrf_token"]')->attr('value');
        self::assertIsString($csrf);

        $client->request('POST', '/login', [
            '_username' => $email,
            '_password' => $password,
            '_csrf_token' => $csrf,
        ]);
        self::assertResponseRedirects($expectedLocation);
    }

    private function logout(KernelBrowser $client): void
    {
        $crawler = $client->request('GET', '/');
        $token = $crawler->filter('form[action="/logout"] input[name="_csrf_token"]')->attr('value');
        self::assertIsString($token);
        $client->request('POST', '/logout', ['_csrf_token' => $token]);
        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Anmelden');
    }

    private function csrfFromForm(Crawler $crawler, string $action): string
    {
        $token = $crawler->filter('form[action="'.$action.'"] input[name="_csrf_token"]')->attr('value');
        self::assertIsString($token);

        return $token;
    }

    private function totpCode(string $secret): string
    {
        if ('' === $secret) {
            throw new \InvalidArgumentException('TOTP secret must not be empty.');
        }

        return TOTP::create($secret, 30, 'sha1', 6, clock: new NativeClock())->now();
    }

    private function wrongCode(string $secret): string
    {
        return \sprintf('%06d', ((int) $this->totpCode($secret) + 1) % 1000000);
    }

    private function encryption(): EncryptionService
    {
        $encryption = self::getContainer()->get(EncryptionService::class);
        self::assertInstanceOf(EncryptionService::class, $encryption);

        return $encryption;
    }

    private function users(): UserRepository
    {
        $users = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);

        return $users;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
