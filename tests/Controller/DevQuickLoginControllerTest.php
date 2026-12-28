<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Controller\DevQuickLoginController;
use App\Dev\DevAccount;
use App\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class DevQuickLoginControllerTest extends WebTestCase
{
    public function testQuickLoginIsShownAndLogsInInDevEnvironment(): void
    {
        $client = $this->createClientAndCleanDatabase();

        $crawler = $client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[action="/dev/quick-login"]');
        self::assertSelectorTextContains('#dev-quick-login-title', 'Entwickler-Schnellzugang');

        $client->submitForm('Als Dev-Admin anmelden');

        self::assertResponseRedirects();
        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Deine Postfächer an einem Ort');
        self::assertStringContainsString('Du bist als Dev-Admin angemeldet.', (string) $crawler->filter('[role="status"]')->text());

        $userRepository = self::getContainer()->get(UserRepository::class);
        $users = $userRepository->findAll();
        self::assertCount(1, $users);
        self::assertSame(DevAccount::EMAIL, $users[0]->getEmail());
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $users[0]->getRoles());
        self::assertNotNull($users[0]->getPassword());
    }

    public function testQuickLoginReusesExistingDevAccount(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $crawler = $client->request('GET', '/login');
        $token = $crawler->filter('form[action="/dev/quick-login"] input[name="_token"]')->attr('value');
        self::assertIsString($token);

        $client->request('POST', '/dev/quick-login', ['_token' => $token]);
        self::assertResponseRedirects();
        $client->request('POST', '/logout', ['_csrf_token' => $this->logoutToken($client)]);
        self::assertResponseRedirects();

        $crawler = $client->request('GET', '/login');
        $token = $crawler->filter('form[action="/dev/quick-login"] input[name="_token"]')->attr('value');
        self::assertIsString($token);
        $client->request('POST', '/dev/quick-login', ['_token' => $token]);
        self::assertResponseRedirects();

        self::assertCount(1, self::getContainer()->get(UserRepository::class)->findAll());
    }

    public function testQuickLoginRequiresValidCsrfToken(): void
    {
        $client = $this->createClientAndCleanDatabase();
        $client->request('GET', '/login');

        $client->request('POST', '/dev/quick-login', ['_token' => 'invalid-token']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], self::getContainer()->get(UserRepository::class)->findAll());
    }

    public function testQuickLoginIsHiddenInProdEnvironment(): void
    {
        self::assertFalse(DevAccount::isAllowedEnvironment('prod'));
        self::assertFalse(DevAccount::isAllowedEnvironment('staging'));
        self::assertTrue(DevAccount::isAllowedEnvironment('dev'));
        self::assertTrue(DevAccount::isAllowedEnvironment('test'));
    }

    public function testQuickLoginRouteIsNotFoundOutsideDevAndTest(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $controller = new DevQuickLoginController(
            $container->get(Security::class),
            $container->get(UserRepository::class),
            $container->get(EntityManagerInterface::class),
            $container->get(UserPasswordHasherInterface::class),
            $container->get(TranslatorInterface::class),
            'prod',
        );

        $this->expectException(NotFoundHttpException::class);
        $controller->login(Request::create('/dev/quick-login', 'POST'));
    }

    private function createClientAndCleanDatabase(): KernelBrowser
    {
        $client = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM app_user');

        return $client;
    }

    private function logoutToken(KernelBrowser $client): string
    {
        $crawler = $client->request('GET', '/');
        $token = $crawler->filter('form[action="/logout"] input[name="_csrf_token"]')->attr('value');
        self::assertIsString($token);

        return $token;
    }
}
