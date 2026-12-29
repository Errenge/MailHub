<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Entity\Account;
use App\Entity\Attachment;
use App\Entity\Folder;
use App\Entity\Message;
use App\Enum\MailProvider;
use App\Enum\SpecialFolderRole;
use App\Enum\TlsMode;
use App\Repository\AttachmentRepository;
use App\Repository\FolderRepository;
use App\Repository\MessageRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Imap\Exception\ImapException;
use App\Service\Imap\Exception\ImapOperationException;
use App\Service\Imap\MailboxClientInterface;
use App\Service\Mail\MailActionService;
use App\Service\Mail\MessageCleanupService;
use App\Service\Sync\AccountSyncLock;
use App\Tests\Support\FakeMailboxClient;
use App\Tests\Support\FakeMailboxSession;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class MailActionServiceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private FolderRepository $folders;
    private MessageRepository $messages;
    private AttachmentRepository $attachments;
    private AttachmentStorage $attachmentStorage;
    private MessageCleanupService $messageCleanup;
    private AccountSyncLock $accountLock;
    private Connection $connection;
    private Account $account;
    private Folder $inbox;
    private Folder $archive;

    /** @var list<string> */
    private array $createdStoragePaths = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->folders = $container->get(FolderRepository::class);
        $this->messages = $container->get(MessageRepository::class);
        $this->attachments = $container->get(AttachmentRepository::class);
        $this->attachmentStorage = $container->get(AttachmentStorage::class);
        $this->messageCleanup = $container->get(MessageCleanupService::class);
        $this->accountLock = $container->get(AccountSyncLock::class);
        $this->connection = $container->get(Connection::class);
        $this->createdStoragePaths = [];
        $this->cleanupDatabase();
        $this->account = $this->createAccount('Action Mail', 'action@example.com');
        $this->inbox = $this->createFolder($this->account, 'INBOX', SpecialFolderRole::Inbox);
        $this->archive = $this->createFolder($this->account, 'Archive', SpecialFolderRole::Other);
    }

    protected function tearDown(): void
    {
        $paths = array_merge($this->attachments->findAllStoragePaths(), $this->createdStoragePaths);

        foreach (array_unique($paths) as $storagePath) {
            $this->attachmentStorage->delete($storagePath);
        }

        $this->cleanupDatabase();
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testSetReadAndFlaggedUpdateImapAndLocalCache(): void
    {
        $message = $this->createMessage($this->inbox, 5);
        $session = new FakeMailboxSession();
        $service = $this->createService(new FakeMailboxClient(session: $session));

        $service->setRead($message, true);

        self::assertTrue($session->closed);
        self::assertSame([
            ['action' => 'storeFlag', 'path' => 'INBOX', 'uid' => 5, 'flag' => '\\Seen', 'add' => true],
        ], $session->actionCalls);
        self::assertTrue($message->isRead());
        self::assertFalse($message->isFlagged());

        $session->closed = false;
        $session->actionCalls = [];
        $service->setFlagged($message, true);

        self::assertTrue($session->closed);
        self::assertSame([
            ['action' => 'storeFlag', 'path' => 'INBOX', 'uid' => 5, 'flag' => '\\Flagged', 'add' => true],
        ], $session->actionCalls);
        self::assertTrue($message->isRead());
        self::assertTrue($message->isFlagged());

        $session->closed = false;
        $session->actionCalls = [];
        $service->setRead($message, false);

        self::assertSame([
            ['action' => 'storeFlag', 'path' => 'INBOX', 'uid' => 5, 'flag' => '\\Seen', 'add' => false],
        ], $session->actionCalls);
        self::assertFalse($message->isRead());
        self::assertTrue($message->isFlagged());

        $session->closed = false;
        $session->actionCalls = [];
        $service->setFlagged($message, false);

        self::assertSame([
            ['action' => 'storeFlag', 'path' => 'INBOX', 'uid' => 5, 'flag' => '\\Flagged', 'add' => false],
        ], $session->actionCalls);
        self::assertFalse($message->isRead());
        self::assertFalse($message->isFlagged());
    }

    public function testFlagFailureLeavesLocalMessageUnchanged(): void
    {
        $message = $this->createMessage($this->inbox, 5, isRead: true);
        $session = new FakeMailboxSession();
        $session->actionFailure = new ImapOperationException('Flag update failed.', 'IMAP_FLAG_UPDATE_FAILED');
        $session->failAction = 'storeFlag';
        $service = $this->createService(new FakeMailboxClient(session: $session));

        $this->assertImapError('IMAP_FLAG_UPDATE_FAILED', static fn () => $service->setRead($message, false));

        self::assertTrue($session->closed);
        self::assertTrue($message->isRead());
        self::assertNotNull($this->messages->findOneByFolderAndUid($this->inbox, 5));
    }

    public function testActionIsRejectedWhileAccountLockIsHeld(): void
    {
        $message = $this->createMessage($this->inbox, 6);
        $lock = $this->accountLock->acquire($this->account->getId()->toRfc4122());
        self::assertNotNull($lock);

        try {
            $session = new FakeMailboxSession();
            $client = new FakeMailboxClient(session: $session);
            $service = $this->createService($client);

            $this->assertImapError('MAIL_ACTION_ACCOUNT_BUSY', static fn () => $service->setRead($message, true));

            self::assertSame(0, $client->openSessionCalls);
            self::assertFalse($session->closed);
            self::assertFalse($message->isRead());
        } finally {
            $lock->release();
        }
    }

    public function testMoveUsesMoveCapabilityAndUpdatesFolderUidAndKeepsCache(): void
    {
        $message = $this->createMessage($this->inbox, 7);
        $message->setSnippet('Preview');
        $message->setBodyContent('Body text', '<p>Body text</p>');
        $this->entityManager->flush();
        $storagePath = $this->attachFile($message, 'Attachment data');
        $session = new FakeMailboxSession();
        $session->newUid = 42;
        $service = $this->createService(new FakeMailboxClient(session: $session));

        $service->move($message, $this->archive);

        self::assertTrue($session->closed);
        self::assertSame([
            ['action' => 'move', 'path' => 'INBOX', 'uid' => 7, 'target' => 'Archive'],
        ], $session->actionCalls);
        self::assertSame($this->archive, $message->getFolder());
        self::assertSame(42, $message->getUid());
        self::assertSame('Preview', $message->getSnippet());
        self::assertSame('Body text', $message->getBodyText());
        self::assertSame([42], array_keys($this->messages->findByFolderIndexedByUid($this->archive)));
        self::assertSame([], $this->messages->findByFolderIndexedByUid($this->inbox));
        self::assertCount(1, $this->attachments->findByMessage($message));
        self::assertNotNull($this->attachmentStorage->resolveExistingPath($storagePath));
    }

    public function testMoveFallsBackToCopyDeletedAndUidExpungeWhenMoveIsUnavailable(): void
    {
        $message = $this->createMessage($this->inbox, 9);
        $session = new FakeMailboxSession();
        $session->capabilities = ['IMAP4rev1', 'UIDPLUS'];
        $session->newUid = 88;
        $service = $this->createService(new FakeMailboxClient(session: $session));

        $service->move($message, $this->archive);

        self::assertTrue($session->closed);
        self::assertSame([
            ['action' => 'copy', 'path' => 'INBOX', 'uid' => 9, 'target' => 'Archive'],
            ['action' => 'storeFlag', 'path' => 'INBOX', 'uid' => 9, 'flag' => '\\Deleted', 'add' => true],
            ['action' => 'uidExpunge', 'path' => 'INBOX', 'uid' => 9],
        ], $session->actionCalls);
        self::assertSame($this->archive, $message->getFolder());
        self::assertSame(88, $message->getUid());
        self::assertSame([88], array_keys($this->messages->findByFolderIndexedByUid($this->archive)));
    }

    public function testMoveWithoutMoveOrUidplusIsRejectedWithoutRemoteChanges(): void
    {
        $message = $this->createMessage($this->inbox, 9);
        $session = new FakeMailboxSession();
        $session->capabilities = ['IMAP4rev1'];
        $service = $this->createService(new FakeMailboxClient(session: $session));

        $this->assertImapError('MAIL_ACTION_MOVE_UNSUPPORTED', fn () => $service->move($message, $this->archive));

        self::assertTrue($session->closed);
        self::assertSame([], $session->actionCalls);
        self::assertSame($this->inbox, $message->getFolder());
        self::assertSame(9, $message->getUid());
    }

    public function testMoveWithoutCopyUidRemovesLocalCacheAndFiles(): void
    {
        $message = $this->createMessage($this->inbox, 11);
        $message->setBodyContent('Cached body', null);
        $this->entityManager->flush();
        $storagePath = $this->attachFile($message, 'Attachment data');
        $messageId = $message->getId();
        $session = new FakeMailboxSession();
        $session->newUid = null;
        $service = $this->createService(new FakeMailboxClient(session: $session));

        $service->move($message, $this->archive);

        self::assertSame([
            ['action' => 'move', 'path' => 'INBOX', 'uid' => 11, 'target' => 'Archive'],
        ], $session->actionCalls);
        self::assertNull($this->messages->find($messageId));
        self::assertSame([], $this->messages->findByFolderIndexedByUid($this->inbox));
        self::assertSame([], $this->messages->findByFolderIndexedByUid($this->archive));
        self::assertSame([], $this->attachments->findAllStoragePaths());
        self::assertNull($this->attachmentStorage->resolveExistingPath($storagePath));
    }

    public function testMoveToConflictingTargetUidRemovesStaleLocalMessageAndFiles(): void
    {
        $source = $this->createMessage($this->inbox, 10, 'Current Mail');
        $sourcePath = $this->attachFile($source, 'Current attachment');
        $stale = $this->createMessage($this->archive, 55, 'Stale Mail');
        $stalePath = $this->attachFile($stale, 'Stale attachment');
        $staleId = $stale->getId();
        $session = new FakeMailboxSession();
        $session->newUid = 55;
        $service = $this->createService(new FakeMailboxClient(session: $session));

        $service->move($source, $this->archive);

        $messages = $this->messages->findByFolderIndexedByUid($this->archive);
        self::assertSame([55], array_keys($messages));
        self::assertSame('Current Mail', $messages[55]->getSubject());
        self::assertNull($this->messages->find($staleId));
        self::assertCount(1, $this->attachments->findByMessage($source));
        self::assertSame([$sourcePath], $this->attachments->findAllStoragePaths());
        self::assertNotNull($this->attachmentStorage->resolveExistingPath($sourcePath));
        self::assertNull($this->attachmentStorage->resolveExistingPath($stalePath));
    }

    public function testMoveRejectsInvalidTargetWithoutOpeningSession(): void
    {
        $otherAccount = $this->createAccount('Other Mail', 'other@example.com');
        $otherFolder = $this->createFolder($otherAccount, 'Archive', SpecialFolderRole::Other);
        $inactiveFolder = $this->createFolder($this->account, 'Inactive', SpecialFolderRole::Other, active: false);
        $message = $this->createMessage($this->inbox, 12);
        $session = new FakeMailboxSession();
        $client = new FakeMailboxClient(session: $session);
        $service = $this->createService($client);

        foreach ([$otherFolder, $inactiveFolder, $this->inbox] as $target) {
            $this->assertImapError('MAIL_ACTION_INVALID_TARGET', static fn () => $service->move($message, $target));
        }

        self::assertSame(0, $client->openSessionCalls);
        self::assertFalse($session->closed);
        self::assertSame([], $session->actionCalls);
        self::assertSame($this->inbox, $message->getFolder());
        self::assertSame(12, $message->getUid());
    }

    public function testMoveRemoteFailureLeavesLocalCacheAndFilesUnchanged(): void
    {
        $message = $this->createMessage($this->inbox, 13);
        $storagePath = $this->attachFile($message, 'Attachment data');
        $session = new FakeMailboxSession();
        $session->actionFailure = new ImapOperationException('Move failed.', 'IMAP_MOVE_FAILED');
        $session->failAction = 'move';
        $service = $this->createService(new FakeMailboxClient(session: $session));

        $this->assertImapError('IMAP_MOVE_FAILED', fn () => $service->move($message, $this->archive));

        self::assertTrue($session->closed);
        self::assertSame([
            ['action' => 'move', 'path' => 'INBOX', 'uid' => 13, 'target' => 'Archive'],
        ], $session->actionCalls);
        self::assertSame($this->inbox, $message->getFolder());
        self::assertSame(13, $message->getUid());
        self::assertCount(1, $this->attachments->findByMessage($message));
        self::assertNotNull($this->attachmentStorage->resolveExistingPath($storagePath));
    }

    public function testFallbackFailureAfterCopyLeavesLocalCacheAndFilesUnchanged(): void
    {
        $message = $this->createMessage($this->inbox, 14);
        $storagePath = $this->attachFile($message, 'Attachment data');
        $session = new FakeMailboxSession();
        $session->capabilities = ['IMAP4rev1', 'UIDPLUS'];
        $session->newUid = 501;
        $session->actionFailure = new ImapOperationException('Flag update failed.', 'IMAP_FLAG_UPDATE_FAILED');
        $session->failAction = 'storeFlag';
        $service = $this->createService(new FakeMailboxClient(session: $session));

        $this->assertImapError('IMAP_FLAG_UPDATE_FAILED', fn () => $service->move($message, $this->archive));

        self::assertTrue($session->closed);
        self::assertSame([
            ['action' => 'copy', 'path' => 'INBOX', 'uid' => 14, 'target' => 'Archive'],
            ['action' => 'storeFlag', 'path' => 'INBOX', 'uid' => 14, 'flag' => '\\Deleted', 'add' => true],
        ], $session->actionCalls);
        self::assertSame($this->inbox, $message->getFolder());
        self::assertSame(14, $message->getUid());
        self::assertNotNull($this->attachmentStorage->resolveExistingPath($storagePath));
    }

    public function testDeleteMovesMessageToTrashByDefault(): void
    {
        $trash = $this->createFolder($this->account, 'Trash', SpecialFolderRole::Trash);
        $message = $this->createMessage($this->inbox, 20);
        $storagePath = $this->attachFile($message, 'Attachment data');
        $session = new FakeMailboxSession();
        $session->newUid = 123;
        $service = $this->createService(new FakeMailboxClient(session: $session));

        $service->delete($message);

        self::assertTrue($session->closed);
        self::assertSame([
            ['action' => 'move', 'path' => 'INBOX', 'uid' => 20, 'target' => 'Trash'],
        ], $session->actionCalls);
        self::assertSame($trash, $message->getFolder());
        self::assertSame(123, $message->getUid());
        self::assertNotNull($this->attachmentStorage->resolveExistingPath($storagePath));
        self::assertSame([], $this->messages->findByFolderIndexedByUid($this->inbox));
        self::assertSame([123], array_keys($this->messages->findByFolderIndexedByUid($trash)));
    }

    public function testDeleteRejectsWhenTrashFolderIsMissing(): void
    {
        $message = $this->createMessage($this->inbox, 21);
        $this->createFolder($this->account, 'Disabled Trash', SpecialFolderRole::Trash, active: false);
        $session = new FakeMailboxSession();
        $client = new FakeMailboxClient(session: $session);
        $service = $this->createService($client);

        $this->assertImapError('MAIL_ACTION_TRASH_NOT_FOUND', static fn () => $service->delete($message));

        self::assertSame(0, $client->openSessionCalls);
        self::assertFalse($session->closed);
        self::assertSame($this->inbox, $message->getFolder());
        self::assertSame(21, $message->getUid());
    }

    public function testDeleteRejectsMessageAlreadyInTrash(): void
    {
        $trash = $this->createFolder($this->account, 'Trash', SpecialFolderRole::Trash);
        $message = $this->createMessage($trash, 22);
        $session = new FakeMailboxSession();
        $client = new FakeMailboxClient(session: $session);
        $service = $this->createService($client);

        $this->assertImapError('MAIL_ACTION_ALREADY_IN_TRASH', static fn () => $service->delete($message));

        self::assertSame(0, $client->openSessionCalls);
        self::assertSame([], $session->actionCalls);
        self::assertSame($trash, $message->getFolder());
    }

    public function testPermanentDeleteRequiresUidplusAndMakesNoChanges(): void
    {
        $message = $this->createMessage($this->inbox, 23);
        $storagePath = $this->attachFile($message, 'Attachment data');
        $session = new FakeMailboxSession();
        $session->capabilities = ['IMAP4rev1', 'MOVE'];
        $service = $this->createService(new FakeMailboxClient(session: $session));

        $this->assertImapError('MAIL_ACTION_PERMANENT_DELETE_UNSUPPORTED', static fn () => $service->delete($message, true));

        self::assertTrue($session->closed);
        self::assertSame([], $session->actionCalls);
        self::assertSame($this->inbox, $message->getFolder());
        self::assertSame(23, $message->getUid());
        self::assertNotNull($this->messages->findOneByFolderAndUid($this->inbox, 23));
        self::assertNotNull($this->attachmentStorage->resolveExistingPath($storagePath));
    }

    public function testPermanentDeleteUsesTargetedExpungeAndRemovesLocalCacheAndFiles(): void
    {
        $message = $this->createMessage($this->inbox, 24);
        $storagePath = $this->attachFile($message, 'Attachment data');
        $messageId = $message->getId();
        $session = new FakeMailboxSession();
        $session->capabilities = ['IMAP4rev1', 'UIDPLUS'];
        $service = $this->createService(new FakeMailboxClient(session: $session));

        $service->delete($message, true);

        self::assertTrue($session->closed);
        self::assertSame([
            ['action' => 'storeFlag', 'path' => 'INBOX', 'uid' => 24, 'flag' => '\\Deleted', 'add' => true],
            ['action' => 'uidExpunge', 'path' => 'INBOX', 'uid' => 24],
        ], $session->actionCalls);
        self::assertNull($this->messages->find($messageId));
        self::assertSame([], $this->messages->findByFolderIndexedByUid($this->inbox));
        self::assertSame([], $this->attachments->findAllStoragePaths());
        self::assertNull($this->attachmentStorage->resolveExistingPath($storagePath));
    }

    public function testPermanentDeleteFailureLeavesLocalCacheAndFilesUnchanged(): void
    {
        $message = $this->createMessage($this->inbox, 25);
        $storagePath = $this->attachFile($message, 'Attachment data');
        $messageId = $message->getId();
        $session = new FakeMailboxSession();
        $session->capabilities = ['IMAP4rev1', 'UIDPLUS'];
        $session->actionFailure = new ImapOperationException('Expunge failed.', 'IMAP_EXPUNGE_FAILED');
        $session->failAction = 'uidExpunge';
        $service = $this->createService(new FakeMailboxClient(session: $session));

        $this->assertImapError('IMAP_EXPUNGE_FAILED', static fn () => $service->delete($message, true));

        self::assertTrue($session->closed);
        self::assertSame([
            ['action' => 'storeFlag', 'path' => 'INBOX', 'uid' => 25, 'flag' => '\\Deleted', 'add' => true],
            ['action' => 'uidExpunge', 'path' => 'INBOX', 'uid' => 25],
        ], $session->actionCalls);
        self::assertNotNull($this->messages->find($messageId));
        self::assertSame($this->inbox, $message->getFolder());
        self::assertSame(25, $message->getUid());
        self::assertCount(1, $this->attachments->findByMessage($message));
        self::assertNotNull($this->attachmentStorage->resolveExistingPath($storagePath));
    }

    private function createService(MailboxClientInterface $mailboxClient): MailActionService
    {
        return new MailActionService(
            $mailboxClient,
            $this->entityManager,
            $this->folders,
            $this->messages,
            $this->messageCleanup,
            $this->attachmentStorage,
            $this->accountLock,
        );
    }

    private function createAccount(string $name, string $emailAddress): Account
    {
        $account = new Account(
            name: $name,
            emailAddress: $emailAddress,
            provider: MailProvider::Gmx,
            imapHost: 'imap.example.invalid',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.example.invalid',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    private function createFolder(Account $account, string $name, SpecialFolderRole $role, bool $active = true): Folder
    {
        $folder = new Folder($account, $name, '/', $role);
        $folder->setActive($active);
        $this->entityManager->persist($folder);
        $this->entityManager->flush();

        return $folder;
    }

    private function createMessage(
        Folder $folder,
        int $uid,
        string $subject = 'Test Mail',
        bool $isRead = false,
        bool $isFlagged = false,
    ): Message {
        $message = new Message(
            account: $folder->getAccount(),
            folder: $folder,
            uid: $uid,
            messageId: \sprintf('message-%d@example.com', $uid),
            subject: $subject,
            fromAddresses: [['name' => 'Sender', 'email' => 'sender@example.com']],
            toAddresses: [['name' => 'Recipient', 'email' => 'recipient@example.com']],
            isRead: $isRead,
            isFlagged: $isFlagged,
        );
        $this->entityManager->persist($message);
        $this->entityManager->flush();

        return $message;
    }

    private function attachFile(Message $message, string $contents): string
    {
        $storagePath = $this->attachmentStorage->store($contents);
        $this->createdStoragePaths[] = $storagePath;
        $attachment = new Attachment($message, 'file.txt', 'text/plain', \strlen($contents));
        $attachment->setStoragePath($storagePath);
        $this->entityManager->persist($attachment);
        $this->entityManager->flush();

        return $storagePath;
    }

    private function assertImapError(string $expectedCode, callable $action): void
    {
        try {
            $action();
            self::fail('Expected ImapException.');
        } catch (ImapException $exception) {
            self::assertSame($expectedCode, $exception->getErrorCode());
        }
    }

    private function cleanupDatabase(): void
    {
        $this->connection->executeStatement('DELETE FROM attachment');
        $this->connection->executeStatement('DELETE FROM message');
        $this->connection->executeStatement('DELETE FROM folder');
        $this->connection->executeStatement('DELETE FROM account');
    }
}
