<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class SecurityControllerTest extends WebTestCase
{
    private const PASSWORD = 'correct-horse-battery';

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

        $stylesheet = $crawler->filter('link[rel="stylesheet"]')->attr('href');
        self::assertIsString($stylesheet);
        $client->request('GET', $stylesheet);
        self::assertResponseIsSuccessful();
    }

    public function testLoginWithValidCredentialsRedirectsToHome(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD);
        $csrf = $this->fetchCsrfToken($client);

        $client->request('POST', '/login', [
            '_username' => 'admin@example.com',
            '_password' => self::PASSWORD,
            '_csrf_token' => $csrf,
        ]);

        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Deine Postfächer an einem Ort');
        self::assertSelectorTextContains('body', 'admin@example.com');

        $client->request('GET', '/login');
        self::assertResponseRedirects();
    }

    public function testLoginAcceptsMixedCaseEmail(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD);

        $this->login($client, 'Admin@Example.COM', self::PASSWORD);

        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Deine Postfächer an einem Ort');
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
        $this->createUser('admin@example.com', self::PASSWORD);
        $this->login($client, 'admin@example.com', self::PASSWORD);

        $client->request('GET', '/logout');

        self::assertResponseStatusCodeSame(405);
        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Deine Postfächer an einem Ort');
    }

    public function testLogoutWithPostAndCsrf(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $this->createUser('admin@example.com', self::PASSWORD);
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
        $this->createUser('admin@example.com', self::PASSWORD);
        $this->login($client, 'admin@example.com', self::PASSWORD);

        $client->request('POST', '/logout');
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Deine Postfächer an einem Ort');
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
    }

    private function createClientAndCleanDatabase(): KernelBrowser
    {
        $client = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM app_user');
        $rateLimiterPool = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterPool);
        $rateLimiterPool->clear();

        return $client;
    }

    private function createUser(string $email, string $password, bool $active = true): User
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $passwordHasher = $container->get(UserPasswordHasherInterface::class);
        $user = new User($email);
        $user->setPasswordHash($passwordHasher->hashPassword($user, $password));
        $user->setActive($active);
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
        $client->followRedirect();
    }

    private function assertGuestIsRedirected(KernelBrowser $client): void
    {
        $client->request('GET', '/');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }
}
