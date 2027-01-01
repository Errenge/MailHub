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
use App\Service\Imap\ImapEngineMailboxClient;
use App\Service\Imap\RemoteMessage;
use App\Tests\Support\FakeMailboxClient;
use App\Tests\Support\FakeMailboxSession;
use App\Tests\Support\TwoFactorTestUser;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SearchControllerTest extends WebTestCase
{
    public function testGuestIsRedirectedFromSearchToLogin(): void
    {
        $client = self::createClient();
        $client->request('GET', '/search?q=Test');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testSearchPageShowsFormStartHintAndActiveNavigation(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/search');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Suche');
        self::assertCount(1, $crawler->filter('form[role="search"][action="/search"] input[name="q"]#search-q'));
        self::assertCount(1, $crawler->filter('form[role="search"][action="/search"] input[name="q"]#sidebar-search-q'));
        self::assertCount(1, $crawler->filter('select[name="account"]'));
        self::assertCount(1, $crawler->filter('select[name="folder"]'));
        self::assertStringContainsString('Nachrichten durchsuchen', (string) $crawler->filter('main')->text());
        self::assertSame('page', $crawler->filter('nav[aria-label="Hauptnavigation"] a[href="/search"]')->attr('aria-current'));
        self::assertStringNotContainsString('search.', (string) $client->getResponse()->getContent());
    }

    public function testSearchResultsHighlightSafelyAndEscapeXssPayloads(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount('Work Mail', 'work@example.com');
        $folder = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $message = $this->createMessage(
            $account,
            $folder,
            1,
            'Rechnung <script>alert(1)</script>',
            '<b>Snippet</b> Rechnung',
            'Wichtige Rechnung <img src=x onerror=alert(1)>',
            '<b>Absender</b>',
        );
        $this->entityManager()->flush();
        $messageId = $message->getId()->toRfc4122();

        $crawler = $client->request('GET', '/search?q=Rechnung');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Treffer: 1', (string) $crawler->filter('main')->text());
        self::assertCount(1, $crawler->filter('main a[href="/messages/'.$messageId.'"]'));
        self::assertGreaterThanOrEqual(1, $crawler->filter('main mark')->count());
        $body = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('<script>alert(1)</script>', $body);
        self::assertStringNotContainsString('<img src=x', $body);
        self::assertStringNotContainsString('<b>Absender</b>', $body);
        self::assertStringNotContainsString('<b>Snippet</b>', $body);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $body);
        self::assertStringContainsString('&lt;img src=x onerror=alert', $body);
        self::assertStringContainsString('&lt;b&gt;Absender&lt;/b&gt;', $body);
    }

    public function testSearchFiltersPaginateAndPreserveQueryParameters(): void
    {
        $client = $this->createAuthenticatedClient();
        $work = $this->createAccount('Work Mail', 'work@example.com');
        $private = $this->createAccount('Private Mail', 'private@example.com');
        $workInbox = $this->createFolder($work, 'INBOX', SpecialFolderRole::Inbox);
        $privateInbox = $this->createFolder($private, 'INBOX', SpecialFolderRole::Inbox);

        for ($index = 1; $index <= 26; ++$index) {
            $this->createMessage(
                $work,
                $workInbox,
                $index,
                \sprintf('Projekt %02d', $index),
                'Projekt Beschreibung',
                null,
            );
        }

        $this->createMessage($private, $privateInbox, 99, 'Privates Projekt', 'Privater Eintrag', null);
        $this->entityManager()->flush();
        $workId = $work->getId()->toRfc4122();
        $folderId = $workInbox->getId()->toRfc4122();

        $url = '/search?q=Projekt&account='.$workId.'&folder='.$folderId;
        $crawler = $client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Treffer: 26', (string) $crawler->filter('main')->text());
        self::assertCount(25, $crawler->filter('main ul.divide-y > li'));
        self::assertSame($workId, $crawler->filter('select[name="account"] option[selected]')->attr('value'));
        self::assertSame($folderId, $crawler->filter('select[name="folder"] option[selected]')->attr('value'));
        self::assertStringNotContainsString('Privates Projekt', (string) $crawler->filter('main ul.divide-y')->text());
        $nextUrl = '/search?q=Projekt&account='.$workId.'&folder='.$folderId.'&page=2';
        self::assertCount(1, $crawler->filter('main a[href="'.$nextUrl.'"]'));

        $crawler = $client->request('GET', $nextUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('main ul.divide-y > li'));
        self::assertStringContainsString('Projekt 01', (string) $crawler->filter('main ul.divide-y')->text());

        $crawler = $client->request('GET', $url.'&page=99');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('main ul.divide-y > li'));
        self::assertStringContainsString('Seite 2 von 2', (string) $crawler->filter('main')->text());
    }

    public function testEmptyInvalidAndTooLongQueriesAreHandled(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount('Work Mail', 'work@example.com');
        $folder = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $this->createMessage($account, $folder, 1, 'Wichtige Nachricht', 'Snippet', 'Body');
        $this->entityManager()->flush();

        $crawler = $client->request('GET', '/search?q=%20%20%20');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Nachrichten durchsuchen', (string) $crawler->filter('main')->text());

        $crawler = $client->request('GET', '/search?q=unauffindbar');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Treffer: 0', (string) $crawler->filter('main')->text());
        self::assertStringContainsString('Keine Treffer', (string) $crawler->filter('main')->text());

        $crawler = $client->request('GET', '/search?q=%21%21%21');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Keine Treffer', (string) $crawler->filter('main')->text());

        $client->request('GET', '/search?q='.rawurlencode('<script>alert(1)</script>'));
        self::assertResponseIsSuccessful();
        $body = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('<script>alert(1)</script>', $body);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $body);

        $client->request('GET', '/search?q='.str_repeat('a', 201));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Der Suchbegriff darf höchstens 200 Zeichen lang sein.', (string) $client->getResponse()->getContent());

        $client->request('GET', '/search?q=Test&account=not-a-uuid');
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/search?q=Test&folder=01900000-0000-7000-8000-000000000000');
        self::assertResponseStatusCodeSame(404);
    }

    public function testBodyBecomesSearchableAfterLazyLoadingFromDetail(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount('Work Mail', 'work@example.com');
        $folder = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $message = $this->createMessage($account, $folder, 7, 'Ohne Treffer im Betreff', null, null);
        $this->entityManager()->flush();
        $messageId = $message->getId()->toRfc4122();

        $session = new FakeMailboxSession();
        $session->setRemoteMessage('INBOX', 7, new RemoteMessage(
            text: 'Der Body enthält das Geheimwort.',
            html: null,
            attachments: [],
        ));
        self::getContainer()->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));

        $crawler = $client->request('GET', '/search?q=Geheimwort');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Treffer: 0', (string) $crawler->filter('main')->text());

        $client->request('GET', '/messages/'.$messageId);
        self::assertResponseIsSuccessful();

        $crawler = $client->request('GET', '/search?q=Geheimwort');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Treffer: 1', (string) $crawler->filter('main')->text());
        self::assertCount(1, $crawler->filter('main a[href="/messages/'.$messageId.'"]'));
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

    private function createFolder(Account $account, string $name, SpecialFolderRole $role): Folder
    {
        $folder = new Folder($account, $name, '.', $role);
        $this->entityManager()->persist($folder);

        return $folder;
    }

    private function createMessage(
        Account $account,
        Folder $folder,
        int $uid,
        string $subject,
        ?string $snippet,
        ?string $bodyText,
        string $senderName = 'Sender',
    ): Message {
        $message = new Message(
            account: $account,
            folder: $folder,
            uid: $uid,
            subject: $subject,
            fromAddresses: [['name' => $senderName, 'email' => 'sender@example.test']],
        );

        if (null !== $snippet) {
            $message->setSnippet($snippet);
        }

        if (null !== $bodyText) {
            $message->setBodyContent($bodyText, null);
        }

        $this->entityManager()->persist($message);

        return $message;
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
