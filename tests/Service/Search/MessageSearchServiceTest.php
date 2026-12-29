<?php

declare(strict_types=1);

namespace App\Tests\Service\Search;

use App\Entity\Account;
use App\Entity\Folder;
use App\Entity\Message;
use App\Enum\MailProvider;
use App\Enum\SpecialFolderRole;
use App\Enum\TlsMode;
use App\Service\Search\MessageSearchService;
use App\Service\Search\SearchResultItem;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class MessageSearchServiceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private MessageSearchService $search;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->search = $container->get(MessageSearchService::class);
        $this->cleanupDatabase();
    }

    protected function tearDown(): void
    {
        $this->cleanupDatabase();
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testFindsMatchesInSubjectSenderSnippetAndBodyWithGermanStemming(): void
    {
        $account = $this->createAccount('Work Mail', 'work@example.com');
        $folder = new Folder($account, 'INBOX', '.', SpecialFolderRole::Inbox);
        $this->entityManager->persist($folder);

        $subjectMatch = $this->createMessage(
            $account,
            $folder,
            1,
            'Rechnung Dezember',
            'Bitte bis Freitag zahlen',
            'Die Details stehen in der Anlage.',
            [['name' => 'Alice Absender', 'email' => 'alice@example.test']],
        );
        $bodyMatch = $this->createMessage(
            $account,
            $folder,
            2,
            'Urlaubsplanung',
            'Bitte eintragen',
            'Bitte die Rechnung noch prüfen.',
            [['name' => 'Bob', 'email' => 'bob@example.test']],
        );
        $snippetMatch = $this->createMessage(
            $account,
            $folder,
            3,
            'Newsletter',
            'Sonderangebot nur diese Woche',
            null,
            [['name' => 'Carol', 'email' => 'carol@example.test']],
        );
        $this->entityManager->flush();

        $result = $this->search->search('Rechnung', null, null, 1, 25);
        self::assertSame(2, $result->total);
        self::assertSame(
            [$subjectMatch->getId()->toRfc4122(), $bodyMatch->getId()->toRfc4122()],
            array_map(static fn (SearchResultItem $item): string => $item->message->getId()->toRfc4122(), $result->items),
        );

        $inflected = $this->search->search('Rechnungen', null, null, 1, 25);
        self::assertSame(2, $inflected->total);

        $sender = $this->search->search('Alice', null, null, 1, 25);
        self::assertSame(1, $sender->total);
        self::assertSame($subjectMatch->getId()->toRfc4122(), $sender->items[0]->message->getId()->toRfc4122());

        $snippet = $this->search->search('Sonderangebot', null, null, 1, 25);
        self::assertSame(1, $snippet->total);
        self::assertSame($snippetMatch->getId()->toRfc4122(), $snippet->items[0]->message->getId()->toRfc4122());
    }

    public function testFiltersByAccountAndFolderAndPaginates(): void
    {
        $work = $this->createAccount('Work Mail', 'work@example.com');
        $private = $this->createAccount('Private Mail', 'private@example.com');
        $workInbox = new Folder($work, 'INBOX', '.', SpecialFolderRole::Inbox);
        $workCustom = new Folder($work, 'Projekte', '.', SpecialFolderRole::Other);
        $privateInbox = new Folder($private, 'INBOX', '.', SpecialFolderRole::Inbox);
        $this->entityManager->persist($workInbox);
        $this->entityManager->persist($workCustom);
        $this->entityManager->persist($privateInbox);

        for ($index = 1; $index <= 3; ++$index) {
            $this->createMessage($work, $workInbox, $index, \sprintf('Projekt %d', $index));
        }

        $this->createMessage($work, $workCustom, 4, 'Projekt im eigenen Ordner');
        $this->createMessage($work, $workCustom, 5, 'Noch ein Projekt');
        $this->createMessage($private, $privateInbox, 6, 'Projekt privat');
        $this->entityManager->flush();

        self::assertSame(6, $this->search->search('Projekt', null, null, 1, 25)->total);
        self::assertSame(5, $this->search->search('Projekt', $work, null, 1, 25)->total);
        self::assertSame(2, $this->search->search('Projekt', null, $workCustom, 1, 25)->total);
        self::assertSame(2, $this->search->search('Projekt', $work, $workCustom, 1, 25)->total);

        $pageOne = $this->search->search('Projekt', $work, null, 1, 2);
        self::assertSame(5, $pageOne->total);
        self::assertSame(1, $pageOne->page);
        self::assertSame(3, $pageOne->totalPages);
        self::assertCount(2, $pageOne->items);

        $pageTwo = $this->search->search('Projekt', $work, null, 2, 2);
        self::assertSame(2, $pageTwo->page);
        self::assertCount(2, $pageTwo->items);

        $pageThree = $this->search->search('Projekt', $work, null, 3, 2);
        self::assertSame(3, $pageThree->page);
        self::assertCount(1, $pageThree->items);

        $clamped = $this->search->search('Projekt', $work, null, 99, 2);
        self::assertSame(3, $clamped->page);
        self::assertCount(1, $clamped->items);
    }

    public function testHandlesInjectionAttemptsSpecialCharactersAndEmptyQueries(): void
    {
        $account = $this->createAccount('Work Mail', 'work@example.com');
        $folder = new Folder($account, 'INBOX', '.', SpecialFolderRole::Inbox);
        $this->entityManager->persist($folder);
        $this->createMessage($account, $folder, 1, "O'Reilly Wichtige Nachricht");
        $this->entityManager->flush();

        $injection = $this->search->search("'; DROP TABLE message; --", null, null, 1, 25);
        self::assertSame(0, $injection->total);
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM message');
        self::assertContains($count, [1, '1']);

        self::assertSame(0, $this->search->search('!!!', null, null, 1, 25)->total);
        self::assertSame(0, $this->search->search('   ', null, null, 1, 25)->total);
        self::assertSame(1, $this->search->search("O'Reilly", null, null, 1, 25)->total);
        self::assertSame(1, $this->search->search('Wichtige Nachricht', null, null, 1, 25)->total);
    }

    public function testBodyBecomesSearchableAfterLazyLoad(): void
    {
        $account = $this->createAccount('Work Mail', 'work@example.com');
        $folder = new Folder($account, 'INBOX', '.', SpecialFolderRole::Inbox);
        $this->entityManager->persist($folder);
        $message = $this->createMessage($account, $folder, 1, 'Ohne Treffer im Betreff', null, null);

        self::assertSame(0, $this->search->search('Geheimwort', null, null, 1, 25)->total);

        $message->setBodyContent('Der Body enthält das Geheimwort jetzt.', null);
        $this->entityManager->flush();

        $found = $this->search->search('Geheimwort', null, null, 1, 25);
        self::assertSame(1, $found->total);
        self::assertSame($message->getId()->toRfc4122(), $found->items[0]->message->getId()->toRfc4122());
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
        $this->entityManager->persist($account);

        return $account;
    }

    /**
     * @param list<array{name: string, email: string}> $fromAddresses
     */
    private function createMessage(
        Account $account,
        Folder $folder,
        int $uid,
        string $subject,
        ?string $snippet = null,
        ?string $bodyText = null,
        array $fromAddresses = [['name' => 'Sender', 'email' => 'sender@example.test']],
    ): Message {
        $message = new Message(
            account: $account,
            folder: $folder,
            uid: $uid,
            subject: $subject,
            fromAddresses: $fromAddresses,
        );

        if (null !== $snippet) {
            $message->setSnippet($snippet);
        }

        if (null !== $bodyText) {
            $message->setBodyContent($bodyText, null);
        }

        $this->entityManager->persist($message);

        return $message;
    }

    private function cleanupDatabase(): void
    {
        $this->connection->executeStatement('DELETE FROM attachment');
        $this->connection->executeStatement('DELETE FROM message');
        $this->connection->executeStatement('DELETE FROM folder');
        $this->connection->executeStatement('DELETE FROM account');
    }
}
