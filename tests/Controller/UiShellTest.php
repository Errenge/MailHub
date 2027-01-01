<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Tests\Support\TwoFactorTestUser;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class UiShellTest extends WebTestCase
{
    public function testLoggedInShellRendersNavigationSkipLinkAndSingleMain(): void
    {
        $client = $this->createClientWithUser();
        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSame('de', $crawler->filter('html')->attr('lang'));
        self::assertSame(1, $crawler->filter('main')->count());
        self::assertSame('main', $crawler->filter('main')->attr('id'));
        self::assertSame('Zum Inhalt springen', trim((string) $crawler->filter('a[href="#main"]')->text()));

        $nav = $crawler->filter('nav[aria-label="Hauptnavigation"]');
        self::assertCount(1, $nav);
        $inbox = $nav->filter('a[href="/"]');
        self::assertSame('Posteingang', trim((string) $inbox->text()));
        self::assertSame('page', $inbox->attr('aria-current'));

        $accounts = $nav->filter('a[href="/accounts"]');
        self::assertCount(1, $accounts);
        self::assertSame('Konten', trim((string) $accounts->text()));
        $search = $nav->filter('a[href="/search"]');
        self::assertCount(1, $search);
        self::assertSame('Suche', trim((string) $search->text()));
        self::assertSame(0, $nav->filter('span[aria-disabled="true"]')->count());
        self::assertStringNotContainsString('Folgt in einem späteren Schritt', (string) $nav->text());

        self::assertCount(1, $crawler->filter('form[action="/logout"]'));
        self::assertStringContainsString('Abmelden', (string) $crawler->filter('form[action="/logout"] button')->text());
        self::assertStringContainsString('admin@example.com', (string) $crawler->filter('header')->text());

        $themeToggle = $crawler->filter('header button[data-controller="theme"]');
        self::assertCount(1, $themeToggle);
        self::assertSame('Zum dunklen Design wechseln', $themeToggle->attr('aria-label'));
        self::assertSame('Zum dunklen Design wechseln', $themeToggle->attr('data-theme-dark-label-value'));
        self::assertSame('Zum hellen Design wechseln', $themeToggle->attr('data-theme-light-label-value'));
        self::assertStringContainsString("localStorage.getItem('mailhub.theme')", (string) $client->getResponse()->getContent());
    }

    public function testGuestShellHasSkipLinkAndSingleMainButNoNavigation(): void
    {
        $client = self::createClient();
        $crawler = $client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSame(1, $crawler->filter('main')->count());
        self::assertSame(1, $crawler->filter('a[href="#main"]')->count());
        self::assertCount(0, $crawler->filter('header'));
        self::assertCount(0, $crawler->filter('nav[aria-label="Hauptnavigation"]'));
        self::assertCount(0, $crawler->filter('form[action="/logout"]'));
        self::assertCount(1, $crawler->filter('main button[data-controller="theme"]'));
        self::assertStringNotContainsString('admin@example.com', (string) $crawler->filter('body')->text());
    }

    public function testGermanTranslationsAreLoaded(): void
    {
        self::createClient();
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $expected = [
            'app.name' => 'MailHub',
            'layout.skip_to_content' => 'Zum Inhalt springen',
            'theme.switch_to_dark' => 'Zum dunklen Design wechseln',
            'theme.switch_to_light' => 'Zum hellen Design wechseln',
            'nav.main' => 'Hauptnavigation',
            'nav.inbox' => 'Posteingang',
            'nav.accounts' => 'Konten',
            'nav.search' => 'Suche',
            'inbox.title' => 'Posteingang',
            'search.title' => 'Suche',
            'search.submit' => 'Suchen',
            'login.title' => 'Anmelden',
            'login.email' => 'E-Mail-Adresse',
            'login.password' => 'Passwort',
            'login.submit' => 'Anmelden',
            'login.logout' => 'Abmelden',
            'pagination.label' => 'Seitennavigation',
            'pagination.previous' => 'Zurück',
            'pagination.next' => 'Weiter',
            'confirm.title' => 'Bitte bestätigen',
            'confirm.cancel' => 'Abbrechen',
            'confirm.proceed' => 'Bestätigen',
        ];

        foreach ($expected as $key => $value) {
            self::assertSame($value, $translator->trans($key), $key);
        }

        self::assertSame('Seite 2 von 3', $translator->trans('pagination.page_of', ['%page%' => 2, '%total%' => 3]));
    }

    private function createClientWithUser(): KernelBrowser
    {
        $client = self::createClient();
        $container = self::getContainer();
        $container->get(Connection::class)->executeStatement('DELETE FROM app_user');
        $entityManager = $container->get(EntityManagerInterface::class);
        $user = TwoFactorTestUser::enable(new User('admin@example.com', 'not-used-in-this-test'));
        $entityManager->persist($user);
        $entityManager->flush();
        $client->loginUser($user);

        return $client;
    }
}
