<?php

declare(strict_types=1);

namespace App\Tests\Service\Sync;

use App\Entity\Account;
use App\Entity\Attachment;
use App\Enum\AccountStatus;
use App\Enum\MailProvider;
use App\Enum\SpecialFolderRole;
use App\Enum\TlsMode;
use App\Repository\AttachmentRepository;
use App\Repository\FolderRepository;
use App\Repository\MessageRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Crypto\EncryptionService;
use App\Service\Imap\Exception\ImapAuthenticationException;
use App\Service\Imap\Exception\ImapConnectionException;
use App\Service\Imap\RemoteAddress;
use App\Service\Imap\RemoteFolder;
use App\Service\Imap\RemoteFolderStatus;
use App\Service\Imap\RemoteMessageHeader;
use App\Service\Mail\MessageCleanupService;
use App\Service\Sync\SyncService;
use App\Tests\Support\FakeMailboxClient;
use App\Tests\Support\FakeMailboxSession;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SyncServiceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private FolderRepository $folders;
    private MessageRepository $messages;
    private EncryptionService $encryption;
    private Connection $connection;
    private MessageCleanupService $messageCleanup;
    private AttachmentStorage $attachmentStorage;
    private AttachmentRepository $attachments;
    private Account $account;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->folders = $container->get(FolderRepository::class);
        $this->messages = $container->get(MessageRepository::class);
        $this->encryption = $container->get(EncryptionService::class);
        $this->connection = $container->get(Connection::class);
        $this->messageCleanup = $container->get(MessageCleanupService::class);
        $this->attachmentStorage = $container->get(AttachmentStorage::class);
        $this->attachments = $container->get(AttachmentRepository::class);
        $this->cleanupDatabase();
        $this->account = $this->createPersistedAccount();
    }

    protected function tearDown(): void
    {
        foreach ($this->attachments->findAllStoragePaths() as $storagePath) {
            $this->attachmentStorage->delete($storagePath);
        }

        $this->cleanupDatabase();
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testInitialSyncStoresFoldersAndMessages(): void
    {
        $session = new FakeMailboxSession();
        $session->addFolder(new RemoteFolder('INBOX', 'INBOX', '/', ['\HasNoChildren']), new RemoteFolderStatus(100, 3, 50));
        $session->setMessage('INBOX', $this->header(1, 'Hello', ['\Seen', '\Flagged'], hasAttachments: true));
        $session->setMessage('INBOX', $this->header(2, 'Second'));

        $this->createSyncService($session)->syncAccount($this->account);

        self::assertTrue($session->closed);
        self::assertSame(AccountStatus::Connected, $this->account->getStatus());
        self::assertNull($this->account->getLastSyncError());
        self::assertNotNull($this->account->getLastSyncedAt());

        $folder = $this->folders->findOneByAccountAndName($this->account, 'INBOX');
        self::assertNotNull($folder);
        self::assertSame('/', $folder->getDelimiter());
        self::assertSame(SpecialFolderRole::Inbox, $folder->getRole());
        self::assertSame(100, $folder->getUidValidity());
        self::assertSame(3, $folder->getUidNext());
        self::assertSame(50, $folder->getHighestModseq());
        self::assertTrue($folder->isActive());
        self::assertNotNull($folder->getLastSyncedAt());

        $messages = $this->messages->findByFolderIndexedByUid($folder);
        self::assertCount(2, $messages);

        $first = $messages[1];
        self::assertSame('Hello', $first->getSubject());
        self::assertSame('message-1@example.com', $first->getMessageId());
        self::assertSame([['name' => 'Sender', 'email' => 'sender@example.com']], $first->getFromAddresses());
        self::assertSame([['name' => 'Recipient', 'email' => 'recipient@example.com']], $first->getToAddresses());
        self::assertSame('parent@example.com', $first->getInReplyTo());
        self::assertSame(['root@example.com', 'parent@example.com'], $first->getReferences());
        self::assertSame(1234, $first->getSize());
        self::assertTrue($first->hasAttachments());
        self::assertTrue($first->isRead());
        self::assertTrue($first->isFlagged());

        $second = $messages[2];
        self::assertSame('Second', $second->getSubject());
        self::assertNull($second->getDate());
        self::assertFalse($second->isRead());
        self::assertFalse($second->isFlagged());
    }

    public function testRepeatedSyncIsIdempotentAndUpdatesFlagsAndNewMessages(): void
    {
        $session = new FakeMailboxSession();
        $session->addFolder(new RemoteFolder('INBOX', 'INBOX', '/', []), new RemoteFolderStatus(100, 2));
        $session->setMessage('INBOX', $this->header(1, 'First'));

        $sync = $this->createSyncService($session);
        $sync->syncAccount($this->account);
        $folder = $this->folders->findOneByAccountAndName($this->account, 'INBOX');
        self::assertNotNull($folder);
        $messageId = $this->messages->findByFolderIndexedByUid($folder)[1]->getId();

        $sync->syncAccount($this->account);

        $messages = $this->messages->findByFolderIndexedByUid($folder);
        self::assertCount(1, $messages);
        self::assertSame($messageId, $messages[1]->getId());

        $session->setFlags('INBOX', 1, ['\Seen']);
        $session->setMessage('INBOX', $this->header(2, 'New Mail', ['\Flagged']));
        $sync->syncAccount($this->account);

        $messages = $this->messages->findByFolderIndexedByUid($folder);
        self::assertCount(2, $messages);
        self::assertTrue($messages[1]->isRead());
        self::assertFalse($messages[1]->isFlagged());
        self::assertFalse($messages[2]->isRead());
        self::assertTrue($messages[2]->isFlagged());
        self::assertSame(1, \count($this->folders->findByAccount($this->account)));
    }

    public function testRemovesVanishedMessages(): void
    {
        $session = new FakeMailboxSession();
        $session->addFolder(new RemoteFolder('INBOX', 'INBOX', '/', []), new RemoteFolderStatus(100, 3));
        $session->setMessage('INBOX', $this->header(1, 'One'));
        $session->setMessage('INBOX', $this->header(2, 'Two'));
        $sync = $this->createSyncService($session);
        $sync->syncAccount($this->account);
        $folder = $this->folders->findOneByAccountAndName($this->account, 'INBOX');
        self::assertNotNull($folder);

        $session->removeMessage('INBOX', 1);
        $sync->syncAccount($this->account);

        $messages = $this->messages->findByFolderIndexedByUid($folder);
        self::assertSame([2], array_keys($messages));
    }

    public function testRemovesAttachmentFilesWhenMessageVanishes(): void
    {
        $session = new FakeMailboxSession();
        $session->addFolder(new RemoteFolder('INBOX', 'INBOX', '/', []), new RemoteFolderStatus(100, 3));
        $session->setMessage('INBOX', $this->header(1, 'One'));
        $session->setMessage('INBOX', $this->header(2, 'Two'));
        $sync = $this->createSyncService($session);
        $sync->syncAccount($this->account);
        $folder = $this->folders->findOneByAccountAndName($this->account, 'INBOX');
        self::assertNotNull($folder);
        $message = $this->messages->findByFolderIndexedByUid($folder)[1] ?? null;
        self::assertNotNull($message);
        $storagePath = $this->attachmentStorage->store('vanish-data');
        $attachment = new Attachment($message, 'vanish.txt', 'text/plain', 11);
        $attachment->setStoragePath($storagePath);
        $this->entityManager->persist($attachment);
        $this->entityManager->flush();

        $session->removeMessage('INBOX', 1);
        $sync->syncAccount($this->account);

        self::assertNull($this->attachmentStorage->resolveExistingPath($storagePath));
        self::assertSame([], $this->attachments->findAllStoragePaths());
    }

    public function testRemovesAttachmentFilesOnUidValidityChange(): void
    {
        $session = new FakeMailboxSession();
        $session->addFolder(new RemoteFolder('INBOX', 'INBOX', '/', []), new RemoteFolderStatus(100, 3));
        $session->setMessage('INBOX', $this->header(1, 'Old'));
        $sync = $this->createSyncService($session);
        $sync->syncAccount($this->account);
        $folder = $this->folders->findOneByAccountAndName($this->account, 'INBOX');
        self::assertNotNull($folder);
        $message = $this->messages->findByFolderIndexedByUid($folder)[1] ?? null;
        self::assertNotNull($message);
        $storagePath = $this->attachmentStorage->store('uidvalidity-data');
        $attachment = new Attachment($message, 'uidvalidity.txt', 'text/plain', 16);
        $attachment->setStoragePath($storagePath);
        $this->entityManager->persist($attachment);
        $this->entityManager->flush();

        $session->statuses['INBOX'] = new RemoteFolderStatus(200, 3);
        $sync->syncAccount($this->account);

        self::assertNull($this->attachmentStorage->resolveExistingPath($storagePath));
        self::assertSame([], $this->attachments->findAllStoragePaths());
    }

    public function testUidValidityChangeRebuildsFolderEvenWithSameUid(): void
    {
        $session = new FakeMailboxSession();
        $session->addFolder(new RemoteFolder('INBOX', 'INBOX', '/', []), new RemoteFolderStatus(100, 3));
        $session->setMessage('INBOX', $this->header(1, 'Old One'));
        $sync = $this->createSyncService($session);
        $sync->syncAccount($this->account);
        $folder = $this->folders->findOneByAccountAndName($this->account, 'INBOX');
        self::assertNotNull($folder);
        $oldMessageId = $this->messages->findByFolderIndexedByUid($folder)[1]->getId();

        $session->statuses['INBOX'] = new RemoteFolderStatus(200, 3);
        $session->setMessage('INBOX', $this->header(1, 'New UID One', ['\Flagged']));
        $sync->syncAccount($this->account);

        $this->entityManager->clear();
        $folder = $this->folders->findOneByAccountAndName($this->account, 'INBOX');
        self::assertNotNull($folder);
        self::assertSame(200, $folder->getUidValidity());
        $messages = $this->messages->findByFolderIndexedByUid($folder);
        self::assertSame([1], array_keys($messages));
        self::assertSame('New UID One', $messages[1]->getSubject());
        self::assertTrue($messages[1]->isFlagged());
        self::assertNotSame($oldMessageId->toRfc4122(), $messages[1]->getId()->toRfc4122());

        $session->statuses['INBOX'] = new RemoteFolderStatus(300, 1);
        $session->removeMessage('INBOX', 1);
        $sync->syncAccount($this->account);
        self::assertSame([], $this->messages->findByFolderIndexedByUid($folder));
    }

    public function testAccountsAreSyncedInIsolation(): void
    {
        $secondAccount = $this->createPersistedAccount('Second Mail', 'second@example.com');
        $firstSession = new FakeMailboxSession();
        $firstSession->addFolder(new RemoteFolder('INBOX', 'INBOX', '/', []), new RemoteFolderStatus(100, 2));
        $firstSession->setMessage('INBOX', $this->header(1, 'First Account'));
        $secondSession = new FakeMailboxSession();
        $secondSession->addFolder(new RemoteFolder('INBOX', 'INBOX', '/', []), new RemoteFolderStatus(100, 2));
        $secondSession->setMessage('INBOX', $this->header(1, 'Second Account'));

        $this->createSyncService($firstSession)->syncAccount($this->account);
        $this->createSyncService($secondSession)->syncAccount($secondAccount);

        $firstFolder = $this->folders->findOneByAccountAndName($this->account, 'INBOX');
        $secondFolder = $this->folders->findOneByAccountAndName($secondAccount, 'INBOX');
        self::assertNotNull($firstFolder);
        self::assertNotNull($secondFolder);
        self::assertNotSame($firstFolder->getId()->toRfc4122(), $secondFolder->getId()->toRfc4122());
        self::assertSame('First Account', $this->messages->findByFolderIndexedByUid($firstFolder)[1]->getSubject());
        self::assertSame('Second Account', $this->messages->findByFolderIndexedByUid($secondFolder)[1]->getSubject());

        $firstSession->removeMessage('INBOX', 1);
        $this->createSyncService($firstSession)->syncAccount($this->account);
        self::assertSame([], $this->messages->findByFolderIndexedByUid($firstFolder));
        self::assertCount(1, $this->messages->findByFolderIndexedByUid($secondFolder));
    }

    public function testUnexpectedFailureMarksAccountAsErrorAndRethrows(): void
    {
        $session = new FakeMailboxSession();
        $session->listFoldersFailure = new \RuntimeException('unexpected parser failure');
        $sync = $this->createSyncService($session);

        try {
            $sync->syncAccount($this->account);
            self::fail('Expected RuntimeException.');
        } catch (\RuntimeException $exception) {
            self::assertSame('unexpected parser failure', $exception->getMessage());
        }

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Account::class, $this->account->getId());
        self::assertNotNull($reloaded);
        self::assertSame(AccountStatus::Error, $reloaded->getStatus());
        self::assertSame('SYNC_FAILED', $reloaded->getLastSyncError());
    }

    public function testMarksVanishedFoldersInactiveAndSkipsNonSelectableFolders(): void
    {
        $session = new FakeMailboxSession();
        $session->addFolder(new RemoteFolder('INBOX', 'INBOX', '/', []), new RemoteFolderStatus(100, 2));
        $session->addFolder(new RemoteFolder('Sent', 'Sent', '/', ['\Sent']), new RemoteFolderStatus(10, 2));
        $session->addFolder(new RemoteFolder('[Gmail]', '[Gmail]', '/', ['\Noselect']), new RemoteFolderStatus(1, 1));
        $session->setMessage('INBOX', $this->header(1, 'Inbox Mail'));
        $session->setMessage('Sent', $this->header(1, 'Sent Mail'));
        $sync = $this->createSyncService($session);

        $sync->syncAccount($this->account);

        $inbox = $this->folders->findOneByAccountAndName($this->account, 'INBOX');
        $sent = $this->folders->findOneByAccountAndName($this->account, 'Sent');
        $gmail = $this->folders->findOneByAccountAndName($this->account, '[Gmail]');
        self::assertNotNull($inbox);
        self::assertNotNull($sent);
        self::assertNotNull($gmail);
        self::assertSame(SpecialFolderRole::Sent, $sent->getRole());
        self::assertSame(SpecialFolderRole::Other, $gmail->getRole());
        self::assertFalse($gmail->isActive());
        self::assertCount(1, $this->messages->findByFolderIndexedByUid($inbox));
        self::assertCount(1, $this->messages->findByFolderIndexedByUid($sent));
        self::assertCount(0, $this->messages->findByFolderIndexedByUid($gmail));

        $session->removeFolder('Sent');
        $sync->syncAccount($this->account);

        $this->entityManager->clear();
        $sent = $this->folders->findOneByAccountAndName($this->account, 'Sent');
        self::assertNotNull($sent);
        self::assertFalse($sent->isActive());
        $inbox = $this->folders->findOneByAccountAndName($this->account, 'INBOX');
        self::assertNotNull($inbox);
        self::assertTrue($inbox->isActive());
    }

    public function testFailedConnectionMarksAccountAsErrorAndRethrows(): void
    {
        $client = new FakeMailboxClient(exception: new ImapConnectionException('Could not connect to the IMAP server.', 'IMAP_CONNECTION_FAILED'));
        $sync = new SyncService($client, $this->entityManager, $this->folders, $this->messages, $this->messageCleanup);

        try {
            $sync->syncAccount($this->account);
            self::fail('Expected ImapConnectionException.');
        } catch (ImapConnectionException $exception) {
            self::assertSame('IMAP_CONNECTION_FAILED', $exception->getErrorCode());
        }

        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(Account::class, $this->account->getId());
        self::assertNotNull($reloaded);
        self::assertSame(AccountStatus::Error, $reloaded->getStatus());
        self::assertSame('IMAP_CONNECTION_FAILED', $reloaded->getLastSyncError());
        self::assertNull($reloaded->getLastSyncedAt());
    }

    public function testOAuthReconnectErrorKeepsAccountDisconnected(): void
    {
        $client = new FakeMailboxClient(exception: new ImapAuthenticationException('OAuth authentication failed.', 'OAUTH_RECONNECT_REQUIRED'));
        $sync = new SyncService($client, $this->entityManager, $this->folders, $this->messages, $this->messageCleanup);

        try {
            $sync->syncAccount($this->account);
            self::fail('Expected ImapAuthenticationException.');
        } catch (ImapAuthenticationException $exception) {
            self::assertSame('OAUTH_RECONNECT_REQUIRED', $exception->getErrorCode());
        }

        $reloaded = $this->entityManager->find(Account::class, $this->account->getId());
        self::assertNotNull($reloaded);
        self::assertSame(AccountStatus::Disconnected, $reloaded->getStatus());
        self::assertSame('OAUTH_RECONNECT_REQUIRED', $reloaded->getLastSyncError());
    }

    public function testOAuthTransientErrorMarksAccountAsError(): void
    {
        $client = new FakeMailboxClient(exception: new ImapAuthenticationException('OAuth authentication failed.', 'OAUTH_REFRESH_FAILED'));
        $sync = new SyncService($client, $this->entityManager, $this->folders, $this->messages, $this->messageCleanup);

        try {
            $sync->syncAccount($this->account);
            self::fail('Expected ImapAuthenticationException.');
        } catch (ImapAuthenticationException $exception) {
            self::assertSame('OAUTH_REFRESH_FAILED', $exception->getErrorCode());
        }

        $reloaded = $this->entityManager->find(Account::class, $this->account->getId());
        self::assertNotNull($reloaded);
        self::assertSame(AccountStatus::Error, $reloaded->getStatus());
        self::assertSame('OAUTH_REFRESH_FAILED', $reloaded->getLastSyncError());
    }

    public function testFolderRolesAreDetectedFromFlags(): void
    {
        $session = new FakeMailboxSession();
        $session->addFolder(new RemoteFolder('INBOX', 'INBOX', '/', []), new RemoteFolderStatus(1, 1));
        $session->addFolder(new RemoteFolder('@Trash', 'Trash', '/', ['\Trash']), new RemoteFolderStatus(2, 1));
        $session->addFolder(new RemoteFolder('@Spam', 'Spam', '/', ['\Junk']), new RemoteFolderStatus(3, 1));
        $this->createSyncService($session)->syncAccount($this->account);

        $inbox = $this->folders->findOneByAccountAndName($this->account, 'INBOX');
        $trash = $this->folders->findOneByAccountAndName($this->account, '@Trash');
        $spam = $this->folders->findOneByAccountAndName($this->account, '@Spam');
        self::assertNotNull($inbox);
        self::assertNotNull($trash);
        self::assertNotNull($spam);
        self::assertSame(SpecialFolderRole::Inbox, $inbox->getRole());
        self::assertSame(SpecialFolderRole::Trash, $trash->getRole());
        self::assertSame(SpecialFolderRole::Spam, $spam->getRole());
    }

    private function createSyncService(FakeMailboxSession $session): SyncService
    {
        return new SyncService(
            new FakeMailboxClient(session: $session),
            $this->entityManager,
            $this->folders,
            $this->messages,
            $this->messageCleanup,
        );
    }

    /**
     * @param list<string> $flags
     */
    private function header(int $uid, string $subject, array $flags = [], bool $hasAttachments = false): RemoteMessageHeader
    {
        return new RemoteMessageHeader(
            uid: $uid,
            messageId: \sprintf('message-%d@example.com', $uid),
            subject: $subject,
            fromAddresses: [new RemoteAddress('sender@example.com', 'Sender')],
            toAddresses: [new RemoteAddress('recipient@example.com', 'Recipient')],
            ccAddresses: [],
            replyToAddresses: [],
            inReplyTo: 1 === $uid ? 'parent@example.com' : null,
            references: 1 === $uid ? ['root@example.com', 'parent@example.com'] : [],
            date: 1 === $uid ? new \DateTimeImmutable('2026-12-20 12:00:00') : null,
            size: 1 === $uid ? 1234 : 500,
            flags: $flags,
            hasAttachments: $hasAttachments,
        );
    }

    private function createPersistedAccount(string $name = 'Sync Mail', string $emailAddress = 'sync@example.com'): Account
    {
        $account = new Account(
            name: $name,
            emailAddress: $emailAddress,
            provider: MailProvider::Gmx,
            imapHost: 'imap.gmx.net',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmx.net',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
        $account->setEncryptedPassword($this->encryption->encrypt('sync-password'));
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    private function cleanupDatabase(): void
    {
        $this->connection->executeStatement('DELETE FROM attachment');
        $this->connection->executeStatement('DELETE FROM message');
        $this->connection->executeStatement('DELETE FROM folder');
        $this->connection->executeStatement('DELETE FROM account');
    }
}
