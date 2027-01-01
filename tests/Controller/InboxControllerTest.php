<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Account;
use App\Entity\Folder;
use App\Entity\Message;
use App\Entity\User;
use App\Enum\MailProvider;
use App\Enum\SpecialFolderRole;
use App\Enum\TlsMode;
use App\Tests\Support\TwoFactorTestUser;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class InboxControllerTest extends WebTestCase
{
    public function testGuestIsRedirectedFromInboxAndFolderToLogin(): void
    {
        $client = self::createClient();

        $client->request('GET', '/');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));

        $client->request('GET', '/folders/01900000-0000-7000-8000-000000000000');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testUnifiedInboxShowsOnlyInboxMessagesWithMarkersAndNavigation(): void
    {
        $client = $this->createAuthenticatedClient();
        $work = $this->createAccount('Work Mail', 'work@example.com');
        $private = $this->createAccount('Private Mail', 'private@example.com');
        $workInbox = $this->createFolder($work, 'INBOX', SpecialFolderRole::Inbox);
        $privateInbox = $this->createFolder($private, 'INBOX', SpecialFolderRole::Inbox);
        $sent = $this->createFolder($work, 'Sent', SpecialFolderRole::Sent);
        $custom = $this->createFolder($work, 'Arbeit', SpecialFolderRole::Other);
        $inactiveInbox = $this->createFolder($work, 'Versteckt', SpecialFolderRole::Inbox, active: false);
        $this->createMessage(
            $work,
            $workInbox,
            1,
            'Rechnung Dezember',
            new \DateTimeImmutable('2026-12-29 10:00:00'),
            snippet: 'Bitte bis Freitag zahlen',
            fromAddresses: [['name' => 'Alice', 'email' => 'alice@example.com']],
            hasAttachments: true,
        );
        $this->createMessage(
            $private,
            $privateInbox,
            2,
            'Willkommen',
            new \DateTimeImmutable('2026-12-28 09:00:00'),
            isRead: true,
        );
        $this->createMessage($work, $sent, 3, 'Nur im Gesendet', new \DateTimeImmutable('2026-12-29 12:00:00'));
        $this->createMessage($work, $custom, 4, 'Nur im Ordner', new \DateTimeImmutable('2026-12-29 13:00:00'));
        $this->createMessage($work, $inactiveInbox, 5, 'Nur inaktiv', new \DateTimeImmutable('2026-12-29 14:00:00'));
        $this->createMessage(
            $work,
            $workInbox,
            6,
            null,
            new \DateTimeImmutable('2026-12-27 08:00:00'),
            isRead: true,
            fromAddresses: [['name' => 'Bob', 'email' => 'bob@example.com']],
        );
        $this->entityManager()->flush();

        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Posteingang');
        $content = (string) $crawler->filter('section[aria-labelledby="inbox-heading"]')->text();
        self::assertStringContainsString('Rechnung Dezember', $content);
        self::assertStringContainsString('Bitte bis Freitag zahlen', $content);
        self::assertStringContainsString('Alice', $content);
        self::assertStringContainsString('Work Mail', $content);
        self::assertStringContainsString('Willkommen', $content);
        self::assertStringContainsString('Unbekannter Absender', $content);
        self::assertStringContainsString('(Kein Betreff)', $content);
        self::assertStringContainsString('Ungelesen', $content);
        self::assertStringContainsString('Mit Anhang', $content);
        self::assertStringNotContainsString('Nur im Gesendet', $content);
        self::assertStringNotContainsString('Nur im Ordner', $content);
        self::assertStringNotContainsString('Nur inaktiv', $content);

        $rows = $crawler->filter('section[aria-labelledby="inbox-heading"] ul.divide-y > li');
        self::assertCount(3, $rows);
        self::assertStringContainsString('Rechnung Dezember', (string) $rows->eq(0)->text());
        self::assertStringContainsString('(Kein Betreff)', (string) $rows->eq(2)->text());

        $navigation = $crawler->filter('nav[aria-label="Postfächer und Ordner"]');
        self::assertCount(1, $navigation);
        $unifiedInbox = $navigation->filter('a[href="/"]');
        self::assertSame('page', $unifiedInbox->attr('aria-current'));
        self::assertStringContainsString('1', (string) $unifiedInbox->text());
        self::assertCount(1, $navigation->filter('a[href="/?account='.$work->getId()->toRfc4122().'"]'));
        self::assertCount(1, $navigation->filter('a[href="/?account='.$private->getId()->toRfc4122().'"]'));
        self::assertCount(1, $navigation->filter('a[href="/folders/'.$custom->getId()->toRfc4122().'"]'));
        self::assertCount(0, $navigation->filter('a[href="/folders/'.$inactiveInbox->getId()->toRfc4122().'"]'));
        self::assertStringNotContainsString('Versteckt', (string) $navigation->text());
    }

    public function testAccountAndUnreadFiltersAndResetLinks(): void
    {
        $client = $this->createAuthenticatedClient();
        $work = $this->createAccount('Work Mail', 'work@example.com');
        $private = $this->createAccount('Private Mail', 'private@example.com');
        $workInbox = $this->createFolder($work, 'INBOX', SpecialFolderRole::Inbox);
        $privateInbox = $this->createFolder($private, 'INBOX', SpecialFolderRole::Inbox);
        $this->createMessage($work, $workInbox, 1, 'Work Ungelesen', new \DateTimeImmutable('2026-12-29 10:00:00'));
        $this->createMessage($work, $workInbox, 2, 'Work Gelesen', new \DateTimeImmutable('2026-12-29 09:00:00'), isRead: true);
        $this->createMessage($private, $privateInbox, 3, 'Private Ungelesen', new \DateTimeImmutable('2026-12-29 11:00:00'));
        $this->entityManager()->flush();
        $workId = $work->getId()->toRfc4122();

        $crawler = $client->request('GET', '/?account='.$workId);
        self::assertResponseIsSuccessful();
        $content = (string) $crawler->filter('section[aria-labelledby="inbox-heading"]')->text();
        self::assertStringContainsString('Work Ungelesen', $content);
        self::assertStringContainsString('Work Gelesen', $content);
        self::assertStringNotContainsString('Private Ungelesen', $content);
        self::assertStringContainsString('Gefiltert nach Konto: Work Mail', $content);
        self::assertCount(1, $this->link($crawler, 'section[aria-labelledby="inbox-heading"]', '/', 'Filter zurücksetzen'));
        self::assertSame('page', $crawler->filter('nav[aria-label="Postfächer und Ordner"] a[href="/?account='.$workId.'"]')->attr('aria-current'));
        self::assertNull($crawler->filter('nav[aria-label="Postfächer und Ordner"] > div a[href="/"]')->attr('aria-current'));
        self::assertCount(1, $this->link($crawler, 'section[aria-labelledby="inbox-heading"]', '/?account='.$workId.'&unread=1', 'Nur ungelesen'));

        $crawler = $client->request('GET', '/?account='.$workId.'&unread=1');
        self::assertResponseIsSuccessful();
        $content = (string) $crawler->filter('section[aria-labelledby="inbox-heading"]')->text();
        self::assertStringContainsString('Work Ungelesen', $content);
        self::assertStringNotContainsString('Work Gelesen', $content);
        self::assertStringNotContainsString('Private Ungelesen', $content);
        $showAll = $this->link($crawler, 'section[aria-labelledby="inbox-heading"]', '/?account='.$workId, 'Alle anzeigen');
        self::assertCount(1, $showAll);
        self::assertSame('true', $showAll->attr('aria-pressed'));

        $crawler = $client->request('GET', '/?unread=1');
        self::assertResponseIsSuccessful();
        $content = (string) $crawler->filter('section[aria-labelledby="inbox-heading"]')->text();
        self::assertStringContainsString('Work Ungelesen', $content);
        self::assertStringContainsString('Private Ungelesen', $content);
        self::assertStringNotContainsString('Work Gelesen', $content);
        self::assertCount(1, $this->link($crawler, 'section[aria-labelledby="inbox-heading"]', '/', 'Alle anzeigen'));

        $crawler = $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $content = (string) $crawler->filter('section[aria-labelledby="inbox-heading"]')->text();
        self::assertStringContainsString('Work Gelesen', $content);
    }

    public function testFolderViewShowsFolderMessagesAndUnreadFilter(): void
    {
        $client = $this->createAuthenticatedClient();
        $work = $this->createAccount('Work Mail', 'work@example.com');
        $inbox = $this->createFolder($work, 'INBOX', SpecialFolderRole::Inbox);
        $custom = $this->createFolder($work, 'Arbeit', SpecialFolderRole::Other);
        $this->createMessage($work, $inbox, 1, 'Nur im Inbox-Ordner', new \DateTimeImmutable('2026-12-29 12:00:00'));
        $this->createMessage($work, $custom, 2, 'Projekt Alpha', new \DateTimeImmutable('2026-12-29 10:00:00'));
        $this->createMessage($work, $custom, 3, 'Projekt Beta', new \DateTimeImmutable('2026-12-28 10:00:00'), isRead: true);
        $this->entityManager()->flush();
        $customId = $custom->getId()->toRfc4122();

        $crawler = $client->request('GET', '/folders/'.$customId);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Arbeit');
        $content = (string) $crawler->filter('section[aria-labelledby="folder-heading"]')->text();
        self::assertStringContainsString('Konto: Work Mail', $content);
        self::assertStringContainsString('Projekt Alpha', $content);
        self::assertStringContainsString('Projekt Beta', $content);
        self::assertStringNotContainsString('Nur im Inbox-Ordner', $content);
        self::assertSame('page', $crawler->filter('nav[aria-label="Postfächer und Ordner"] a[href="/folders/'.$customId.'"]')->attr('aria-current'));
        self::assertSame('page', $crawler->filter('nav[aria-label="Hauptnavigation"] a[href="/"]')->attr('aria-current'));
        self::assertCount(1, $this->link($crawler, 'section[aria-labelledby="folder-heading"]', '/', 'Zurück zum Posteingang'));

        $crawler = $client->request('GET', '/folders/'.$customId.'?unread=1');
        self::assertResponseIsSuccessful();
        $content = (string) $crawler->filter('section[aria-labelledby="folder-heading"]')->text();
        self::assertStringContainsString('Projekt Alpha', $content);
        self::assertStringNotContainsString('Projekt Beta', $content);
        self::assertCount(1, $this->link($crawler, 'section[aria-labelledby="folder-heading"]', '/folders/'.$customId, 'Alle anzeigen'));

        $crawler = $client->request('GET', '/folders/'.$inbox->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Posteingang');
        self::assertStringContainsString('Nur im Inbox-Ordner', (string) $crawler->filter('section[aria-labelledby="folder-heading"]')->text());
    }

    public function testFlaggedFilterShowsMarkedMessagesAndStarMarker(): void
    {
        $client = $this->createAuthenticatedClient();
        $work = $this->createAccount('Work Mail', 'work@example.com');
        $inbox = $this->createFolder($work, 'INBOX', SpecialFolderRole::Inbox);
        $flagged = $this->createMessage($work, $inbox, 1, 'Markierte Mail', new \DateTimeImmutable('2026-12-29 10:00:00'));
        $flagged->setFlags(false, true);
        $this->createMessage($work, $inbox, 2, 'Normale Mail', new \DateTimeImmutable('2026-12-29 09:00:00'));
        $this->entityManager()->flush();
        $inboxId = $inbox->getId()->toRfc4122();
        $workId = $work->getId()->toRfc4122();

        $crawler = $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $content = (string) $crawler->filter('section[aria-labelledby="inbox-heading"]')->text();
        self::assertStringContainsString('Markierte Mail', $content);
        self::assertStringContainsString('Normale Mail', $content);
        self::assertStringContainsString('Markiert', $content);
        self::assertCount(1, $this->link($crawler, 'section[aria-labelledby="inbox-heading"]', '/?flagged=1', 'Nur markierte'));

        $crawler = $client->request('GET', '/?flagged=1');
        self::assertResponseIsSuccessful();
        $content = (string) $crawler->filter('section[aria-labelledby="inbox-heading"]')->text();
        self::assertStringContainsString('Markierte Mail', $content);
        self::assertStringNotContainsString('Normale Mail', $content);
        self::assertStringContainsString('Nachrichten: 1', $content);
        $showAll = $this->link($crawler, 'section[aria-labelledby="inbox-heading"]', '/', 'Alle anzeigen');
        self::assertCount(1, $showAll);
        self::assertSame('true', $showAll->attr('aria-pressed'));

        $crawler = $client->request('GET', '/folders/'.$inboxId.'?flagged=1');
        self::assertResponseIsSuccessful();
        $content = (string) $crawler->filter('section[aria-labelledby="folder-heading"]')->text();
        self::assertStringContainsString('Markierte Mail', $content);
        self::assertStringNotContainsString('Normale Mail', $content);

        $crawler = $client->request('GET', '/?account='.$workId.'&flagged=1');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Gefiltert nach Konto: Work Mail', (string) $crawler->filter('section[aria-labelledby="inbox-heading"]')->text());
        self::assertCount(1, $this->link($crawler, 'section[aria-labelledby="inbox-heading"]', '/?flagged=1', 'Filter zurücksetzen'));

        $crawler = $client->request('GET', '/?account='.$workId.'&unread=1&flagged=1');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->link($crawler, 'section[aria-labelledby="inbox-heading"]', '/?unread=1&flagged=1', 'Filter zurücksetzen'));
    }

    public function testEmptyStates(): void
    {
        $client = $this->createAuthenticatedClient();

        $crawler = $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Noch keine Konten', (string) $crawler->filter('main')->text());
        self::assertCount(1, $crawler->filter('main a[href="/accounts/new"]'));

        $work = $this->createAccount('Work Mail', 'work@example.com');
        $inbox = $this->createFolder($work, 'INBOX', SpecialFolderRole::Inbox);
        $this->entityManager()->flush();
        $inboxId = $inbox->getId()->toRfc4122();

        $crawler = $client->request('GET', '/');
        self::assertStringContainsString('Noch keine Nachrichten im Posteingang', (string) $crawler->filter('main')->text());
        self::assertCount(1, $crawler->filter('main a[href="/accounts"]'));

        $crawler = $client->request('GET', '/?unread=1');
        self::assertStringContainsString('Keine ungelesenen Nachrichten', (string) $crawler->filter('main')->text());
        self::assertGreaterThanOrEqual(1, $this->link($crawler, 'section[aria-labelledby="inbox-heading"]', '/', 'Alle anzeigen')->count());

        $crawler = $client->request('GET', '/?flagged=1');
        self::assertStringContainsString('Keine markierten Nachrichten', (string) $crawler->filter('main')->text());
        self::assertGreaterThanOrEqual(1, $this->link($crawler, 'section[aria-labelledby="inbox-heading"]', '/', 'Alle anzeigen')->count());

        $crawler = $client->request('GET', '/?unread=1&flagged=1');
        self::assertStringContainsString('Keine passenden Nachrichten', (string) $crawler->filter('main')->text());
        self::assertCount(1, $this->link($crawler, 'section[aria-labelledby="inbox-heading"]', '/', 'Alle anzeigen'));

        $crawler = $client->request('GET', '/folders/'.$inboxId);
        self::assertStringContainsString('Keine Nachrichten in diesem Ordner', (string) $crawler->filter('main')->text());

        $crawler = $client->request('GET', '/folders/'.$inboxId.'?unread=1');
        self::assertStringContainsString('Keine ungelesenen Nachrichten in diesem Ordner', (string) $crawler->filter('main')->text());
        self::assertGreaterThanOrEqual(1, $this->link($crawler, 'section[aria-labelledby="folder-heading"]', '/folders/'.$inboxId, 'Alle anzeigen')->count());

        $crawler = $client->request('GET', '/folders/'.$inboxId.'?flagged=1');
        self::assertStringContainsString('Keine markierten Nachrichten in diesem Ordner', (string) $crawler->filter('main')->text());
        self::assertGreaterThanOrEqual(1, $this->link($crawler, 'section[aria-labelledby="folder-heading"]', '/folders/'.$inboxId, 'Alle anzeigen')->count());

        $crawler = $client->request('GET', '/folders/'.$inboxId.'?unread=1&flagged=1');
        self::assertStringContainsString('Keine passenden Nachrichten in diesem Ordner', (string) $crawler->filter('main')->text());
        self::assertCount(1, $this->link($crawler, 'section[aria-labelledby="folder-heading"]', '/folders/'.$inboxId, 'Alle anzeigen'));
    }

    public function testPaginationOrdersNewestFirstAndPreservesUnreadFilter(): void
    {
        $client = $this->createAuthenticatedClient();
        $work = $this->createAccount('Work Mail', 'work@example.com');
        $inbox = $this->createFolder($work, 'INBOX', SpecialFolderRole::Inbox);
        $base = new \DateTimeImmutable('2026-12-29 08:00:00');

        for ($index = 1; $index <= 26; ++$index) {
            $this->createMessage(
                $work,
                $inbox,
                $index,
                \sprintf('Nachricht %02d', $index),
                $base->modify(\sprintf('+%d minutes', $index)),
            );
        }

        $this->entityManager()->flush();

        $crawler = $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertCount(25, $crawler->filter('section[aria-labelledby="inbox-heading"] ul.divide-y > li'));
        $content = (string) $crawler->filter('section[aria-labelledby="inbox-heading"]')->text();
        self::assertStringContainsString('Nachricht 26', $content);
        self::assertStringNotContainsString('Nachricht 01', $content);
        self::assertCount(1, $crawler->filter('section[aria-labelledby="inbox-heading"] a[href="/?page=2"]'));

        $crawler = $client->request('GET', '/?page=2');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('section[aria-labelledby="inbox-heading"] ul.divide-y > li'));
        self::assertStringContainsString('Nachricht 01', (string) $crawler->filter('section[aria-labelledby="inbox-heading"]')->text());
        self::assertCount(1, $crawler->filter('section[aria-labelledby="inbox-heading"] a[href="/?page=1"]'));

        $crawler = $client->request('GET', '/?page=99');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('section[aria-labelledby="inbox-heading"] ul.divide-y > li'));
        self::assertStringContainsString('Seite 2 von 2', (string) $crawler->filter('section[aria-labelledby="inbox-heading"]')->text());

        $crawler = $client->request('GET', '/?unread=1');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('section[aria-labelledby="inbox-heading"] a[href="/?unread=1&page=2"]'));

        $crawler = $client->request('GET', '/?unread=1&page=2');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('section[aria-labelledby="inbox-heading"] ul.divide-y > li'));
        self::assertStringContainsString('Nachricht 01', (string) $crawler->filter('section[aria-labelledby="inbox-heading"]')->text());
    }

    public function testUnknownAccountOrFolderReturnsNotFound(): void
    {
        $client = $this->createAuthenticatedClient();

        $client->request('GET', '/?account=not-a-uuid');
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/?account=01900000-0000-7000-8000-000000000000');
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/folders/not-a-uuid');
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/folders/01900000-0000-7000-8000-000000000000');
        self::assertResponseStatusCodeSame(404);
    }

    private function createAuthenticatedClient(): KernelBrowser
    {
        $client = self::createClient();
        $this->cleanupDatabase();
        $entityManager = $this->entityManager();
        $user = TwoFactorTestUser::enable(new User('admin@example.com', 'unused'));
        $entityManager->persist($user);
        $entityManager->flush();
        $client->loginUser($user);

        return $client;
    }

    private function createAccount(string $name, string $email): Account
    {
        $account = new Account(
            name: $name,
            emailAddress: $email,
            provider: MailProvider::Gmx,
            imapHost: 'imap.gmx.net',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmx.net',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
        $this->entityManager()->persist($account);

        return $account;
    }

    private function createFolder(Account $account, string $name, SpecialFolderRole $role, bool $active = true): Folder
    {
        $folder = new Folder($account, $name, '.', $role);
        $folder->setActive($active);
        $this->entityManager()->persist($folder);

        return $folder;
    }

    /**
     * @param list<array{name: string, email: string}> $fromAddresses
     */
    private function createMessage(
        Account $account,
        Folder $folder,
        int $uid,
        ?string $subject,
        ?\DateTimeImmutable $date,
        bool $isRead = false,
        bool $hasAttachments = false,
        ?string $snippet = null,
        array $fromAddresses = [],
    ): Message {
        $message = new Message(
            account: $account,
            folder: $folder,
            uid: $uid,
            subject: $subject,
            fromAddresses: $fromAddresses,
            date: $date,
            hasAttachments: $hasAttachments,
            isRead: $isRead,
        );
        $message->setSnippet($snippet);
        $this->entityManager()->persist($message);

        return $message;
    }

    private function link(Crawler $crawler, string $scope, string $href, string $text): Crawler
    {
        return $crawler
            ->filter($scope.' a')
            ->reduce(static fn (Crawler $node): bool => $node->attr('href') === $href && trim((string) $node->text()) === $text);
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function cleanupDatabase(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $connection->executeStatement('DELETE FROM attachment');
        $connection->executeStatement('DELETE FROM message');
        $connection->executeStatement('DELETE FROM folder');
        $connection->executeStatement('DELETE FROM account');
        $connection->executeStatement('DELETE FROM app_user');
    }
}
