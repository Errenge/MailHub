<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Crypto\EncryptionService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class SecurityControllerTest extends WebTestCase
{
    private const PASSWORD = 'correct-horse-battery';
    private const TOTP_SECRET = 'JBSWY3DPEHPK3PXP';

    public function testLoginPageIsPublicAndSendsSecurityHeaders(): void
    {
        $client = $this->createClientAndCleanDatabase();

        $crawler = $client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Anmelden');
        self::assertSelectorExists('form input[name="_username"]');
        self::assertSelectorExists('form input[name="_password"]');
        self::assertSelectorExists('form input[name="_csrf_token"]');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
        self::assertResponseHeaderSame('Referrer-Policy', 'strict-origin-when-cross-origin');
        self::assertResponseHeaderSame('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        self::assertResponseHeaderSame('Cross-Origin-Opener-Policy', 'same-origin');

        $csp = (string) $client->getResponse()->headers->get('Content-Security-Policy');
        self::assertStringContainsString("default-src 'self'", $csp);
        self::assertStringContainsString("frame-ancestors 'none'", $csp);
        self::assertStringContainsString("object-src 'none'", $csp);
        self::assertMatchesRegularExpression("/script-src 'self' 'nonce-([^']+)'/", $csp);
        preg_match("/script-src 'self' 'nonce-([^']+)'/", $csp, $matches);
        $nonce = $matches[1] ?? '';
        self::assertNotSame('', $nonce);
        self::assertSame($nonce, $crawler->filter('script[type="importmap"]')->attr('nonce'));
        self::assertSame($nonce, $crawler->filter('script[nonce]')->first()->attr('nonce'));
        self::assertSame($nonce, $crawler->filter('meta[name="csp-nonce"]')->attr('content'));
        self::assertNull($client->getResponse()->headers->get('Strict-Transport-Security'));

        $stylesheet = $crawler->filter('link[rel="stylesheet"]')->attr('href');
        self::assertIsString($stylesheet);
        $client->request('GET', $stylesheet);
        self::assertResponseIsSuccessful();
    }

    public function testFirstLoginRedirectsToMandatoryTwoFactorSetup(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD);
        $csrf = $this->fetchCsrfToken($client);

        $client->request('POST', '/login', [
            '_username' => 'admin@example.com',
            '_password' => self::PASSWORD,
            '_csrf_token' => $csrf,
        ]);

        self::assertResponseRedirects('/2fa/setup');
        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Zwei-Faktor-Authentifizierung einrichten');
        self::assertStringContainsString('admin@example.com', (string) $crawler->filter('body')->text());

        // The setup gate blocks all mail routes until 2FA is configured.
        $client->request('GET', '/');
        self::assertResponseRedirects('/2fa/setup');
        $client->request('GET', '/accounts');
        self::assertResponseRedirects('/2fa/setup');

        $client->request('GET', '/login');
        self::assertResponseRedirects('/2fa/setup');
    }

    public function testLoginWithEnabledTwoFactorAcceptsMixedCaseEmail(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD, twoFactorEnabled: true);

        $this->login($client, 'Admin@Example.COM', self::PASSWORD);

        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Posteingang');
        self::assertSelectorTextContains('body', 'admin@example.com');
    }

    public function testSessionIdIsRegeneratedOnLogin(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD);
        $crawler = $client->request('GET', '/login');
        $sessionBefore = $client->getRequest()->getSession()->getId();
        $csrf = $crawler->filter('form input[name="_csrf_token"]')->attr('value');
        self::assertIsString($csrf);

        $client->request('POST', '/login', [
            '_username' => 'admin@example.com',
            '_password' => self::PASSWORD,
            '_csrf_token' => $csrf,
        ]);
        self::assertResponseRedirects();
        $client->followRedirect();

        self::assertNotSame($sessionBefore, $client->getRequest()->getSession()->getId());
    }

    public function testSessionCookieConfigurationIsSecure(): void
    {
        $this->createClientAndCleanDatabase();
        $options = self::getContainer()->getParameter('session.storage.options');

        self::assertTrue($options['cookie_httponly']);
        self::assertSame('lax', $options['cookie_samesite']);
        self::assertSame('auto', $options['cookie_secure']);
    }

    public function testWrongPasswordShowsGermanError(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD);
        $csrf = $this->fetchCsrfToken($client);

        $client->request('POST', '/login', [
            '_username' => 'admin@example.com',
            '_password' => 'wrong-password',
            '_csrf_token' => $csrf,
        ]);

        self::assertResponseRedirects();
        $crawler = $client->followRedirect();
        self::assertSame('login-error', $crawler->filter('[role="alert"]')->attr('id'));
        self::assertSelectorTextContains('[role="alert"]', 'E-Mail-Adresse oder Passwort ist falsch.');
        $username = $crawler->filter('input[name="_username"]');
        self::assertSame('admin@example.com', $username->attr('value'));
        self::assertSame('true', $username->attr('aria-invalid'));
        self::assertSame('login-error', $username->attr('aria-describedby'));
        $password = $crawler->filter('input[name="_password"]');
        self::assertSame('true', $password->attr('aria-invalid'));
        self::assertSame('login-error', $password->attr('aria-describedby'));
        $this->assertGuestIsRedirected($client);
    }

    public function testInactiveUserCannotLogin(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('inactive@example.com', self::PASSWORD, false);
        $csrf = $this->fetchCsrfToken($client);

        $client->request('POST', '/login', [
            '_username' => 'inactive@example.com',
            '_password' => self::PASSWORD,
            '_csrf_token' => $csrf,
        ]);

        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'E-Mail-Adresse oder Passwort ist falsch.');
        $this->assertGuestIsRedirected($client);
    }

    public function testInvalidCsrfTokenRejectsLogin(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD);
        $this->fetchCsrfToken($client);

        $client->request('POST', '/login', [
            '_username' => 'admin@example.com',
            '_password' => self::PASSWORD,
            '_csrf_token' => 'invalid-token',
        ]);

        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertSelectorTextContains('[role="alert"]', 'Ungültiges CSRF-Token.');
        $this->assertGuestIsRedirected($client);
    }

    public function testGetLogoutIsRejectedWhileStayingLoggedIn(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD, twoFactorEnabled: true);
        $this->login($client, 'admin@example.com', self::PASSWORD);

        $client->request('GET', '/logout');

        self::assertResponseStatusCodeSame(405);
        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Posteingang');
    }

    public function testLogoutWithPostAndCsrf(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD, twoFactorEnabled: true);
        $this->login($client, 'admin@example.com', self::PASSWORD);

        $crawler = $client->request('GET', '/');
        $token = $crawler->filter('form[action="/logout"] input[name="_csrf_token"]')->attr('value');
        self::assertIsString($token);

        $client->request('POST', '/logout', ['_csrf_token' => $token]);

        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Anmelden');
        $this->assertGuestIsRedirected($client);
    }

    public function testLogoutWithoutCsrfKeepsUserLoggedIn(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD, twoFactorEnabled: true);
        $this->login($client, 'admin@example.com', self::PASSWORD);

        $client->request('POST', '/logout');
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Posteingang');
    }

    public function testLoginIsThrottledAfterFiveFailedAttempts(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $email = \sprintf('throttle-%s@example.com', bin2hex(random_bytes(4)));
        $this->createUser($email, self::PASSWORD);
        $csrf = $this->fetchCsrfToken($client);

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $client->request('POST', '/login', [
                '_username' => $email,
                '_password' => 'wrong-password',
                '_csrf_token' => $csrf,
            ]);
            self::assertResponseRedirects();
        }

        $client->request('POST', '/login', [
            '_username' => $email,
            '_password' => self::PASSWORD,
            '_csrf_token' => $csrf,
        ]);
        self::assertResponseRedirects();
        $client->followRedirect();

        self::assertSelectorTextContains('[role="alert"]', 'Zu viele fehlgeschlagene Anmeldeversuche');
        $this->assertGuestIsRedirected($client);
    }

    public function testHealthEndpointStaysPublic(): void
    {
        $client = $this->createClientAndCleanDatabase();

        $client->request('GET', '/health');

        self::assertResponseIsSuccessful();
        self::assertFalse($client->getResponse()->headers->has('Set-Cookie'));
    }

    private function createClientAndCleanDatabase(): KernelBrowser
    {
        $client = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM app_user');
        foreach (['cache.rate_limiter', 'cache.two_factor_code_reuse'] as $poolId) {
            $pool = self::getContainer()->get($poolId);
            self::assertInstanceOf(CacheItemPoolInterface::class, $pool);
            $pool->clear();
        }

        return $client;
    }

    private function createUser(string $email, string $password, bool $active = true, bool $twoFactorEnabled = false): User
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $passwordHasher = $container->get(UserPasswordHasherInterface::class);
        $user = new User($email);
        $user->setPasswordHash($passwordHasher->hashPassword($user, $password));
        $user->setActive($active);

        if ($twoFactorEnabled) {
            $encryption = $container->get(EncryptionService::class);
            self::assertInstanceOf(EncryptionService::class, $encryption);
            $user->setEncryptedTotpSecret($encryption->encrypt(self::TOTP_SECRET));
            $user->setDecryptedTotpSecret(self::TOTP_SECRET);
            $user->enableTwoFactor(new \DateTimeImmutable(), [password_hash('BACKUPCODE1', \PASSWORD_BCRYPT, ['cost' => 10])]);
        }

        $entityManager->persist($user);
        $entityManager->flush();

        return $user;
    }

    private function fetchCsrfToken(KernelBrowser $client): string
    {
        $crawler = $client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('form input[name="_csrf_token"]')->attr('value');
        self::assertIsString($token);

        return $token;
    }

    private function login(KernelBrowser $client, string $email, string $password): void
    {
        $csrf = $this->fetchCsrfToken($client);
        $client->request('POST', '/login', [
            '_username' => $email,
            '_password' => $password,
            '_csrf_token' => $csrf,
        ]);
        self::assertResponseRedirects();
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringNotContainsString('/2fa/setup', $location);
        $crawler = $client->followRedirect();

        if (str_contains($location, '/2fa')) {
            $users = self::getContainer()->get(UserRepository::class);
            self::assertInstanceOf(UserRepository::class, $users);
            $user = $users->findOneByEmail($email);
            self::assertNotNull($user);
            $secret = $user->getDecryptedTotpSecret();
            self::assertNotNull($secret);
            $authCsrf = $crawler->filter('form[action="/2fa_check"] input[name="_csrf_token"]')->attr('value');
            self::assertIsString($authCsrf);

            $client->request('POST', '/2fa_check', [
                '_auth_code' => $this->totpCode($secret),
                '_csrf_token' => $authCsrf,
            ]);
            self::assertResponseRedirects();
            $client->followRedirect();
        }
    }

    private function totpCode(string $secret): string
    {
        if ('' === $secret) {
            throw new \InvalidArgumentException('TOTP secret must not be empty.');
        }

        return TOTP::create($secret, 30, 'sha1', 6, clock: new NativeClock())->now();
    }

    private function assertGuestIsRedirected(KernelBrowser $client): void
    {
        $client->request('GET', '/');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }
}
