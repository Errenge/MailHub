<?php

declare(strict_types=1);

namespace App\Tests\Repository;

use App\Entity\Account;
use App\Entity\Folder;
use App\Entity\Message;
use App\Enum\MailProvider;
use App\Enum\SpecialFolderRole;
use App\Enum\TlsMode;
use App\Repository\MessageListFilter;
use App\Repository\MessageRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class MessageRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private MessageRepository $messages;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->messages = $container->get(MessageRepository::class);
        $this->connection = $container->get(Connection::class);
        $this->cleanupDatabase();
    }

    protected function tearDown(): void
    {
        $this->cleanupDatabase();
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testInboxFilterIncludesOnlyActiveInboxFoldersFromAllAccountsOrderedByDateDescending(): void
    {
        $work = $this->createAccount('Work Mail', 'work@example.com');
        $private = $this->createAccount('Private Mail', 'private@example.com');
        $workInbox = $this->createFolder($work, 'INBOX', SpecialFolderRole::Inbox);
        $privateInbox = $this->createFolder($private, 'INBOX', SpecialFolderRole::Inbox);
        $sent = $this->createFolder($work, 'Sent', SpecialFolderRole::Sent);
        $custom = $this->createFolder($work, 'Arbeit', SpecialFolderRole::Other);
        $inactiveInbox = $this->createFolder($work, 'Alter Posteingang', SpecialFolderRole::Inbox, active: false);

        $this->createMessage($work, $workInbox, 1, 'Ältere Work', new \DateTimeImmutable('2026-12-28 08:00:00'));
        $this->createMessage($work, $workInbox, 2, 'Neuere Work', new \DateTimeImmutable('2026-12-29 10:00:00'));
        $this->createMessage($work, $workInbox, 3, 'Ohne Datum', null, new \DateTimeImmutable('2026-12-28 12:00:00'));
        $this->createMessage($private, $privateInbox, 4, 'Private Nachricht', new \DateTimeImmutable('2026-12-28 09:30:00'));
        $this->createMessage($work, $sent, 5, 'Gesendet', new \DateTimeImmutable('2026-12-29 11:00:00'));
        $this->createMessage($work, $custom, 6, 'Eigener Ordner', new \DateTimeImmutable('2026-12-29 12:00:00'));
        $this->createMessage($work, $inactiveInbox, 7, 'Inaktiv', new \DateTimeImmutable('2026-12-29 13:00:00'));
        $this->entityManager->flush();

        $filter = new MessageListFilter(inboxOnly: true);
        $subjects = array_map(static fn (Message $message): string => (string) $message->getSubject(), $this->messages->findPage($filter, 25, 0));

        self::assertSame([
            'Neuere Work',
            'Private Nachricht',
            'Ältere Work',
            'Ohne Datum',
        ], $subjects);
        self::assertSame(4, $this->messages->countMatching($filter));
    }

    public function testInboxFilterSupportsAccountAndUnreadOnlyAndPagination(): void
    {
        $work = $this->createAccount('Work Mail', 'work@example.com');
        $private = $this->createAccount('Private Mail', 'private@example.com');
        $workInbox = $this->createFolder($work, 'INBOX', SpecialFolderRole::Inbox);
        $privateInbox = $this->createFolder($private, 'INBOX', SpecialFolderRole::Inbox);
        $this->createMessage($work, $workInbox, 1, 'Work 1', new \DateTimeImmutable('2026-12-28 10:00:00'), isRead: false);
        $this->createMessage($work, $workInbox, 2, 'Work 2', new \DateTimeImmutable('2026-12-28 11:00:00'), isRead: true);
        $this->createMessage($work, $workInbox, 3, 'Work 3', new \DateTimeImmutable('2026-12-28 12:00:00'), isRead: false);
        $this->createMessage($private, $privateInbox, 4, 'Private 1', new \DateTimeImmutable('2026-12-28 13:00:00'), isRead: false);
        $this->entityManager->flush();

        $workFilter = new MessageListFilter(account: $work, inboxOnly: true);
        self::assertSame(['Work 3', 'Work 2', 'Work 1'], $this->subjects($this->messages->findPage($workFilter, 25, 0)));
        self::assertSame(3, $this->messages->countMatching($workFilter));

        $workUnreadFilter = new MessageListFilter(account: $work, inboxOnly: true, unreadOnly: true);
        self::assertSame(['Work 3', 'Work 1'], $this->subjects($this->messages->findPage($workUnreadFilter, 25, 0)));
        self::assertSame(2, $this->messages->countMatching($workUnreadFilter));

        self::assertSame(['Work 3', 'Work 2'], $this->subjects($this->messages->findPage($workFilter, 2, 0)));
        self::assertSame(['Work 1'], $this->subjects($this->messages->findPage($workFilter, 2, 2)));
    }

    public function testFolderFilterSupportsSortingUnreadOnlyAndCounts(): void
    {
        $work = $this->createAccount('Work Mail', 'work@example.com');
        $folder = $this->createFolder($work, 'Arbeit', SpecialFolderRole::Other);
        $other = $this->createFolder($work, 'Privat', SpecialFolderRole::Other);
        $this->createMessage($work, $folder, 1, 'Alt', new \DateTimeImmutable('2026-12-27 10:00:00'), isRead: false);
        $this->createMessage($work, $folder, 2, 'Neu', new \DateTimeImmutable('2026-12-29 10:00:00'), isRead: true);
        $this->createMessage($work, $folder, 3, 'Mitte', new \DateTimeImmutable('2026-12-28 10:00:00'), isRead: false);
        $this->createMessage($work, $other, 4, 'Anderer Ordner', new \DateTimeImmutable('2026-12-29 12:00:00'));
        $this->entityManager->flush();

        $filter = new MessageListFilter(folder: $folder);
        self::assertSame(['Neu', 'Mitte', 'Alt'], $this->subjects($this->messages->findPage($filter, 25, 0)));
        self::assertSame(3, $this->messages->countMatching($filter));

        $unreadFilter = new MessageListFilter(folder: $folder, unreadOnly: true);
        self::assertSame(['Mitte', 'Alt'], $this->subjects($this->messages->findPage($unreadFilter, 25, 0)));
        self::assertSame(2, $this->messages->countMatching($unreadFilter));
    }

    public function testFlaggedOnlyFilterWorksInInboxAndFolderAndCanCombineWithUnread(): void
    {
        $work = $this->createAccount('Work Mail', 'work@example.com');
        $inbox = $this->createFolder($work, 'INBOX', SpecialFolderRole::Inbox);
        $this->createMessage($work, $inbox, 1, 'Markiert Ungelesen', new \DateTimeImmutable('2026-12-29 10:00:00'), isRead: false, isFlagged: true);
        $this->createMessage($work, $inbox, 2, 'Markiert Gelesen', new \DateTimeImmutable('2026-12-29 12:00:00'), isRead: true, isFlagged: true);
        $this->createMessage($work, $inbox, 3, 'Nicht Markiert', new \DateTimeImmutable('2026-12-29 11:00:00'), isRead: false, isFlagged: false);
        $this->entityManager->flush();

        $flaggedInbox = new MessageListFilter(account: $work, inboxOnly: true, flaggedOnly: true);
        self::assertSame(['Markiert Gelesen', 'Markiert Ungelesen'], $this->subjects($this->messages->findPage($flaggedInbox, 25, 0)));
        self::assertSame(2, $this->messages->countMatching($flaggedInbox));

        $flaggedUnread = new MessageListFilter(account: $work, inboxOnly: true, unreadOnly: true, flaggedOnly: true);
        self::assertSame(['Markiert Ungelesen'], $this->subjects($this->messages->findPage($flaggedUnread, 25, 0)));
        self::assertSame(1, $this->messages->countMatching($flaggedUnread));

        $flaggedFolder = new MessageListFilter(folder: $inbox, flaggedOnly: true);
        self::assertSame(['Markiert Gelesen', 'Markiert Ungelesen'], $this->subjects($this->messages->findPage($flaggedFolder, 25, 0)));
    }

    public function testCountUnreadInInboxCountsOnlyActiveInboxFolders(): void
    {
        $work = $this->createAccount('Work Mail', 'work@example.com');
        $private = $this->createAccount('Private Mail', 'private@example.com');
        $workInbox = $this->createFolder($work, 'INBOX', SpecialFolderRole::Inbox);
        $privateInbox = $this->createFolder($private, 'INBOX', SpecialFolderRole::Inbox);
        $sent = $this->createFolder($work, 'Sent', SpecialFolderRole::Sent);
        $inactiveInbox = $this->createFolder($work, 'Alt', SpecialFolderRole::Inbox, active: false);
        $this->createMessage($work, $workInbox, 1, 'Unread Work', new \DateTimeImmutable(), isRead: false);
        $this->createMessage($work, $workInbox, 2, 'Read Work', new \DateTimeImmutable(), isRead: true);
        $this->createMessage($private, $privateInbox, 3, 'Unread Private', new \DateTimeImmutable(), isRead: false);
        $this->createMessage($work, $sent, 4, 'Unread Sent', new \DateTimeImmutable(), isRead: false);
        $this->createMessage($work, $inactiveInbox, 5, 'Unread Inactive', new \DateTimeImmutable(), isRead: false);
        $this->entityManager->flush();

        self::assertSame(2, $this->messages->countUnreadInInbox());
        self::assertSame(1, $this->messages->countUnreadInInbox($work));
        self::assertSame(1, $this->messages->countUnreadInInbox($private));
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

    private function createFolder(Account $account, string $name, SpecialFolderRole $role, bool $active = true): Folder
    {
        $folder = new Folder($account, $name, '.', $role);
        $folder->setActive($active);
        $this->entityManager->persist($folder);

        return $folder;
    }

    private function createMessage(
        Account $account,
        Folder $folder,
        int $uid,
        string $subject,
        ?\DateTimeImmutable $date,
        ?\DateTimeImmutable $createdAt = null,
        bool $isRead = false,
        bool $isFlagged = false,
    ): Message {
        $message = new Message(
            account: $account,
            folder: $folder,
            uid: $uid,
            subject: $subject,
            date: $date,
            isRead: $isRead,
            isFlagged: $isFlagged,
            createdAt: $createdAt,
        );
        $this->entityManager->persist($message);

        return $message;
    }

    /**
     * @param list<Message> $messages
     *
     * @return list<string>
     */
    private function subjects(array $messages): array
    {
        return array_map(static fn (Message $message): string => (string) $message->getSubject(), $messages);
    }

    private function cleanupDatabase(): void
    {
        $this->connection->executeStatement('DELETE FROM attachment');
        $this->connection->executeStatement('DELETE FROM message');
        $this->connection->executeStatement('DELETE FROM folder');
        $this->connection->executeStatement('DELETE FROM account');
    }
}
