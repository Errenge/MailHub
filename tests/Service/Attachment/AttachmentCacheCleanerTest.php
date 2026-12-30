<?php

declare(strict_types=1);

namespace App\Tests\Service\Attachment;

use App\Command\CleanupAttachmentCacheCommand;
use App\Entity\Account;
use App\Entity\Attachment;
use App\Entity\Folder;
use App\Entity\Message;
use App\Enum\MailProvider;
use App\Enum\SpecialFolderRole;
use App\Enum\TlsMode;
use App\Repository\AttachmentRepository;
use App\Repository\MessageRepository;
use App\Service\Attachment\AttachmentCacheCleaner;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Mail\Attachment\OutgoingAttachmentStorage;
use App\Service\Mail\MessageCleanupService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class AttachmentCacheCleanerTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private MessageRepository $messages;
    private AttachmentRepository $attachments;
    private AttachmentStorage $storage;
    private MessageCleanupService $messageCleanup;
    private string $storageDirectory;
    private string $outgoingStorageDirectory;
    private OutgoingAttachmentStorage $outgoingStorage;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->messages = $container->get(MessageRepository::class);
        $this->attachments = $container->get(AttachmentRepository::class);
        $this->cleanupDatabase();
        $projectDir = $container->getParameter('kernel.project_dir');
        $this->storageDirectory = $projectDir.'/var/attachments-test-'.bin2hex(random_bytes(4));
        $this->outgoingStorageDirectory = $projectDir.'/var/mail-attachments-test-'.bin2hex(random_bytes(4));
        $this->storage = new AttachmentStorage($this->storageDirectory);
        $this->outgoingStorage = new OutgoingAttachmentStorage($this->outgoingStorageDirectory);
        $this->messageCleanup = new MessageCleanupService($this->entityManager, $this->attachments, $this->storage);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->storageDirectory);
        $this->removeDirectory($this->outgoingStorageDirectory);
        $this->cleanupDatabase();
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testCleanupDeletesOrphanedFilesAndKeepsReferencedFiles(): void
    {
        $account = $this->createAccount();
        $folder = new Folder($account, 'INBOX', '.', SpecialFolderRole::Inbox);
        $this->entityManager->persist($folder);
        $message = new Message($account, $folder, 1);
        $this->entityManager->persist($message);
        $referencedPath = $this->storage->store('referenced');
        $attachment = new Attachment($message, 'file.txt', 'text/plain', 10);
        $attachment->setStoragePath($referencedPath);
        $this->entityManager->persist($attachment);
        $this->entityManager->flush();

        $this->ensureStorageDirectory();
        file_put_contents($this->storageDirectory.'/orphan.bin', 'orphan-data');

        $result = $this->cleaner(maxBytes: 0, retentionDays: 0)->cleanup();

        self::assertSame(1, $result->orphanFilesDeleted);
        self::assertSame(0, $result->messagesEvicted);
        self::assertFileDoesNotExist($this->storageDirectory.'/orphan.bin');
        self::assertNotNull($this->storage->resolveExistingPath($referencedPath));
    }

    public function testCleanupEvictsCachedBodiesOlderThanRetention(): void
    {
        $account = $this->createAccount();
        $folder = new Folder($account, 'INBOX', '.', SpecialFolderRole::Inbox);
        $this->entityManager->persist($folder);
        $oldMessage = $this->createCachedMessage($account, $folder, 1, 'old-content', new \DateTimeImmutable('-40 days'));
        $newMessage = $this->createCachedMessage($account, $folder, 2, 'new-content', new \DateTimeImmutable('-1 day'));
        $oldAttachment = $this->addAttachment($oldMessage, 'old.txt', 'old-file');
        $newAttachment = $this->addAttachment($newMessage, 'new.txt', 'new-file');
        $oldPath = $oldAttachment->getStoragePath();
        $newPath = $newAttachment->getStoragePath();
        self::assertNotNull($oldPath);
        self::assertNotNull($newPath);
        $this->entityManager->flush();

        $result = $this->cleaner(maxBytes: 0, retentionDays: 30)->cleanup();

        self::assertSame(1, $result->messagesEvicted);
        self::assertSame(1, $result->attachmentsRemoved);
        self::assertNull($this->storage->resolveExistingPath($oldPath));
        self::assertNotNull($this->storage->resolveExistingPath($newPath));

        $this->entityManager->clear();
        $reloadedOld = $this->messages->findOneById($oldMessage->getId()->toRfc4122());
        $reloadedNew = $this->messages->findOneById($newMessage->getId()->toRfc4122());
        self::assertInstanceOf(Message::class, $reloadedOld);
        self::assertNull($reloadedOld->getBodyFetchedAt());
        self::assertNull($reloadedOld->getBodyText());
        self::assertSame([], $this->attachments->findByMessage($reloadedOld));
        self::assertInstanceOf(Message::class, $reloadedNew);
        self::assertNotNull($reloadedNew->getBodyFetchedAt());
        self::assertCount(1, $this->attachments->findByMessage($reloadedNew));
    }

    public function testCleanupEvictsOldestCachedMessagesWhenMaxBytesExceeded(): void
    {
        $account = $this->createAccount();
        $folder = new Folder($account, 'INBOX', '.', SpecialFolderRole::Inbox);
        $this->entityManager->persist($folder);
        $older = $this->createCachedMessage($account, $folder, 1, null, new \DateTimeImmutable('-2 hours'));
        $newer = $this->createCachedMessage($account, $folder, 2, null, new \DateTimeImmutable('-1 hour'));
        $olderAttachment = $this->addAttachment($older, 'older.bin', str_repeat('a', 60));
        $newerAttachment = $this->addAttachment($newer, 'newer.bin', str_repeat('b', 60));
        $olderPath = $olderAttachment->getStoragePath();
        $newerPath = $newerAttachment->getStoragePath();
        self::assertNotNull($olderPath);
        self::assertNotNull($newerPath);
        $this->entityManager->flush();

        $result = $this->cleaner(maxBytes: 100, retentionDays: 0)->cleanup();

        self::assertSame(1, $result->messagesEvicted);
        self::assertSame(1, $result->attachmentsRemoved);
        self::assertSame(60, $result->bytesFreed);
        self::assertNull($this->storage->resolveExistingPath($olderPath));
        self::assertNotNull($this->storage->resolveExistingPath($newerPath));
    }

    public function testCleanupDeletesStaleOutgoingTempFilesAndKeepsFreshOnes(): void
    {
        $source = sys_get_temp_dir().'/mailhub-cleanup-source-'.bin2hex(random_bytes(4)).'.txt';
        file_put_contents($source, 'temporary');

        try {
            $oldPath = $this->outgoingStorage->storeFile($source);
            $freshPath = $this->outgoingStorage->storeFile($source);
        } finally {
            unlink($source);
        }

        $oldFullPath = $this->outgoingStorage->resolveExistingPath($oldPath);
        self::assertNotNull($oldFullPath);
        touch($oldFullPath, time() - 7200);

        $result = $this->cleaner(maxBytes: 0, retentionDays: 0)->cleanup();

        self::assertSame(1, $result->orphanFilesDeleted);
        self::assertGreaterThan(0, $result->bytesFreed);
        self::assertNull($this->outgoingStorage->resolveExistingPath($oldPath));
        self::assertNotNull($this->outgoingStorage->resolveExistingPath($freshPath));
    }

    public function testCleanupCommandPrintsSummary(): void
    {
        $tester = new CommandTester(new CleanupAttachmentCacheCommand($this->cleaner(maxBytes: 0, retentionDays: 0)));

        $tester->execute([]);

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('Removed 0 orphan file(s), evicted 0 cached message(s)', $tester->getDisplay());
    }

    private function cleaner(int $maxBytes, int $retentionDays): AttachmentCacheCleaner
    {
        return new AttachmentCacheCleaner(
            $this->messages,
            $this->attachments,
            $this->storage,
            $this->messageCleanup,
            $maxBytes,
            $retentionDays,
            $this->outgoingStorage,
        );
    }

    private function createAccount(): Account
    {
        $account = new Account(
            name: 'Cleanup Mail',
            emailAddress: 'cleanup@example.com',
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

    private function createCachedMessage(
        Account $account,
        Folder $folder,
        int $uid,
        ?string $bodyText,
        \DateTimeImmutable $fetchedAt,
    ): Message {
        $message = new Message($account, $folder, $uid);
        $message->setBodyContent($bodyText, null, $fetchedAt);
        $this->entityManager->persist($message);

        return $message;
    }

    private function addAttachment(Message $message, string $fileName, string $contents): Attachment
    {
        $storagePath = $this->storage->store($contents);
        $attachment = new Attachment($message, $fileName, 'application/octet-stream', \strlen($contents));
        $attachment->setStoragePath($storagePath);
        $this->entityManager->persist($attachment);

        return $attachment;
    }

    private function ensureStorageDirectory(): void
    {
        if (!is_dir($this->storageDirectory)) {
            mkdir($this->storageDirectory, 0777, true);
        }
    }

    private function cleanupDatabase(): void
    {
        $this->connection->executeStatement('DELETE FROM attachment');
        $this->connection->executeStatement('DELETE FROM message');
        $this->connection->executeStatement('DELETE FROM folder');
        $this->connection->executeStatement('DELETE FROM account');
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
        }

        @rmdir($directory);
    }
}
