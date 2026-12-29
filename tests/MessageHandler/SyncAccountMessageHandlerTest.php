<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Account;
use App\Enum\AccountStatus;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use App\Message\SyncAccountMessage;
use App\MessageHandler\SyncAccountMessageHandler;
use App\Repository\AccountRepository;
use App\Repository\FolderRepository;
use App\Repository\MessageRepository;
use App\Service\Crypto\EncryptionService;
use App\Service\Imap\RemoteAddress;
use App\Service\Imap\RemoteFolder;
use App\Service\Imap\RemoteFolderStatus;
use App\Service\Imap\RemoteMessageHeader;
use App\Service\Mail\MessageCleanupService;
use App\Service\Sync\AccountSyncLock;
use App\Service\Sync\AccountSyncRunner;
use App\Service\Sync\SyncService;
use App\Tests\Support\FakeMailboxClient;
use App\Tests\Support\FakeMailboxSession;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

final class SyncAccountMessageHandlerTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private AccountRepository $accounts;
    private FolderRepository $folders;
    private MessageRepository $messages;
    private EncryptionService $encryption;
    private Connection $connection;
    private AccountSyncLock $lockService;
    private MessageCleanupService $messageCleanup;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->accounts = $container->get(AccountRepository::class);
        $this->folders = $container->get(FolderRepository::class);
        $this->messages = $container->get(MessageRepository::class);
        $this->encryption = $container->get(EncryptionService::class);
        $this->connection = $container->get(Connection::class);
        $this->lockService = $container->get(AccountSyncLock::class);
        $this->messageCleanup = $container->get(MessageCleanupService::class);
        $this->cleanupDatabase();
    }

    protected function tearDown(): void
    {
        $this->cleanupDatabase();
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testSyncsAccountAndReleasesLock(): void
    {
        $account = $this->createPersistedAccount();
        $session = $this->createSession();
        $handler = $this->createHandler($session);

        $handler(new SyncAccountMessage($account->getId()->toRfc4122()));

        self::assertTrue($session->closed);
        $folder = $this->folders->findOneByAccountAndName($account, 'INBOX');
        self::assertNotNull($folder);
        self::assertCount(1, $this->messages->findByFolderIndexedByUid($folder));
        self::assertSame(AccountStatus::Connected, $account->getStatus());

        $lock = $this->lockService->acquire($account->getId()->toRfc4122());
        self::assertNotNull($lock);
        $lock->release();
    }

    public function testSkipsWhenAccountLockIsHeld(): void
    {
        $account = $this->createPersistedAccount();
        $session = $this->createSession();
        $handler = $this->createHandler($session);
        $accountId = $account->getId()->toRfc4122();
        $heldLock = $this->lockService->acquire($accountId);
        self::assertNotNull($heldLock);

        try {
            $handler(new SyncAccountMessage($accountId));
        } finally {
            $heldLock->release();
        }

        self::assertFalse($session->closed);
        self::assertNull($this->folders->findOneByAccountAndName($account, 'INBOX'));

        $handler(new SyncAccountMessage($accountId));

        self::assertTrue($session->closed);
        self::assertNotNull($this->folders->findOneByAccountAndName($account, 'INBOX'));
    }

    public function testUnknownAccountIsIgnoredAndLockIsReleased(): void
    {
        $unknownId = Uuid::v7()->toRfc4122();
        $session = $this->createSession();
        $handler = $this->createHandler($session);

        $handler(new SyncAccountMessage($unknownId));

        self::assertFalse($session->closed);
        $lock = $this->lockService->acquire($unknownId);
        self::assertNotNull($lock);
        $lock->release();
    }

    public function testAsyncTransportPayloadContainsNoSecrets(): void
    {
        $account = $this->createPersistedAccount();
        $accountId = $account->getId()->toRfc4122();
        $bus = self::getContainer()->get(MessageBusInterface::class);

        $bus->dispatch(new SyncAccountMessage($accountId));

        $rows = $this->connection->fetchAllAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = :queue', ['queue' => 'default']);
        self::assertCount(1, $rows);
        $body = $rows[0]['body'] ?? null;
        $headers = $rows[0]['headers'] ?? null;
        self::assertIsString($body);
        self::assertIsString($headers);
        $payload = $body.$headers;
        self::assertStringContainsString($accountId, $payload);
        self::assertStringNotContainsString('handler-secret-password', $payload);
        self::assertStringNotContainsString((string) $account->getEncryptedPassword(), $payload);
    }

    private function createHandler(FakeMailboxSession $session): SyncAccountMessageHandler
    {
        $syncService = new SyncService(
            new FakeMailboxClient(session: $session),
            $this->entityManager,
            $this->folders,
            $this->messages,
            $this->messageCleanup,
        );

        return new SyncAccountMessageHandler($this->accounts, new AccountSyncRunner($syncService, $this->lockService));
    }

    private function createSession(): FakeMailboxSession
    {
        $session = new FakeMailboxSession();
        $session->addFolder(new RemoteFolder('INBOX', 'INBOX', '/', []), new RemoteFolderStatus(100, 2));
        $session->setMessage('INBOX', new RemoteMessageHeader(
            uid: 1,
            messageId: 'message-1@example.com',
            subject: 'Handler Test',
            fromAddresses: [new RemoteAddress('sender@example.com', 'Sender')],
            toAddresses: [new RemoteAddress('handler@example.com', 'Handler')],
            ccAddresses: [],
            replyToAddresses: [],
            inReplyTo: null,
            references: [],
            date: new \DateTimeImmutable('2026-12-22 08:00:00'),
            size: 100,
            flags: [],
            hasAttachments: false,
        ));

        return $session;
    }

    private function createPersistedAccount(): Account
    {
        $account = new Account(
            name: 'Handler Mail',
            emailAddress: 'handler@example.com',
            provider: MailProvider::Gmx,
            imapHost: 'imap.gmx.net',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmx.net',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
        $account->setEncryptedPassword($this->encryption->encrypt('handler-secret-password'));
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    private function cleanupDatabase(): void
    {
        $this->connection->executeStatement('DELETE FROM messenger_messages');
        $this->connection->executeStatement('DELETE FROM attachment');
        $this->connection->executeStatement('DELETE FROM message');
        $this->connection->executeStatement('DELETE FROM folder');
        $this->connection->executeStatement('DELETE FROM account');
    }
}
