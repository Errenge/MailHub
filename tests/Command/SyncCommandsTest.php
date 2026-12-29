<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\SyncAccountCommand;
use App\Command\SyncAllAccountsCommand;
use App\Entity\Account;
use App\Enum\AccountStatus;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use App\Repository\AccountRepository;
use App\Repository\FolderRepository;
use App\Repository\MessageRepository;
use App\Service\Crypto\EncryptionService;
use App\Service\Imap\Exception\ImapConnectionException;
use App\Service\Imap\MailboxClientInterface;
use App\Service\Imap\MailboxSessionInterface;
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
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SyncCommandsTest extends KernelTestCase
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

    public function testSyncAccountCommandSuccess(): void
    {
        $account = $this->createPersistedAccount();
        $session = $this->createSession();
        $tester = $this->runCommand(
            new SyncAccountCommand($this->accounts, $this->createRunner(new FakeMailboxClient(session: $session))),
            ['id' => $account->getId()->toRfc4122()],
        );

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Sync completed for "Sync Mail".', $tester->getDisplay());
        self::assertStringNotContainsString('sync-password', $tester->getDisplay());
        self::assertTrue($session->closed);
        self::assertNotNull($this->folders->findOneByAccountAndName($account, 'INBOX'));
    }

    public function testSyncAccountCommandFailureShowsTechnicalCode(): void
    {
        $account = $this->createPersistedAccount();
        $client = new FakeMailboxClient(exception: new ImapConnectionException('Could not connect to the IMAP server.', 'IMAP_CONNECTION_FAILED'));
        $tester = $this->runCommand(
            new SyncAccountCommand($this->accounts, $this->createRunner($client)),
            ['id' => $account->getId()->toRfc4122()],
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Could not connect to the IMAP server. [IMAP_CONNECTION_FAILED]', $tester->getDisplay());
        self::assertSame(AccountStatus::Error, $account->getStatus());
        self::assertSame('IMAP_CONNECTION_FAILED', $account->getLastSyncError());
    }

    public function testSyncAccountCommandIsSkippedWhenLockIsHeld(): void
    {
        $account = $this->createPersistedAccount();
        $session = $this->createSession();
        $accountId = $account->getId()->toRfc4122();
        $heldLock = $this->lockService->acquire($accountId);
        self::assertNotNull($heldLock);

        try {
            $tester = $this->runCommand(
                new SyncAccountCommand($this->accounts, $this->createRunner(new FakeMailboxClient(session: $session))),
                ['id' => $accountId],
            );
        } finally {
            $heldLock->release();
        }

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('already running; skipped', $tester->getDisplay());
        self::assertFalse($session->closed);
        self::assertNull($this->folders->findOneByAccountAndName($account, 'INBOX'));
    }

    public function testSyncAccountCommandRejectsInvalidIds(): void
    {
        $command = new SyncAccountCommand($this->accounts, $this->createRunner(new FakeMailboxClient()));

        $empty = $this->runCommand($command, ['id' => '   ']);
        self::assertSame(Command::FAILURE, $empty->getStatusCode());
        self::assertStringContainsString('Please provide an account UUID.', $empty->getDisplay());

        $unknown = $this->runCommand($command, ['id' => '01900000-0000-7000-8000-000000000000']);
        self::assertSame(Command::FAILURE, $unknown->getStatusCode());
        self::assertStringContainsString('Account not found.', $unknown->getDisplay());
    }

    public function testSyncRunCommandWithoutAccounts(): void
    {
        $tester = $this->runCommand(
            new SyncAllAccountsCommand($this->accounts, $this->createRunner(new FakeMailboxClient())),
        );

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('No accounts configured.', $tester->getDisplay());
    }

    public function testSyncRunCommandContinuesAfterAccountFailure(): void
    {
        $failing = $this->createPersistedAccount('A Failing Mail', 'failing@example.com');
        $working = $this->createPersistedAccount('B Working Mail', 'working@example.com');
        $session = $this->createSession();
        $failingId = $failing->getId()->toRfc4122();
        $client = new class($failingId, $session) implements MailboxClientInterface {
            public function __construct(
                private readonly string $failingId,
                private readonly MailboxSessionInterface $session,
            ) {
            }

            public function listFolders(Account $account): array
            {
                throw new ImapConnectionException('Could not connect to the IMAP server.', 'IMAP_CONNECTION_FAILED');
            }

            public function openSession(Account $account): MailboxSessionInterface
            {
                if ($account->getId()->toRfc4122() === $this->failingId) {
                    throw new ImapConnectionException('Could not connect to the IMAP server.', 'IMAP_CONNECTION_FAILED');
                }

                return $this->session;
            }
        };

        $tester = $this->runCommand(new SyncAllAccountsCommand($this->accounts, $this->createRunner($client)));

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Sync failed for "A Failing Mail"', $tester->getDisplay());
        self::assertStringContainsString('[IMAP_CONNECTION_FAILED]', $tester->getDisplay());
        self::assertStringContainsString('Synced "B Working Mail".', $tester->getDisplay());
        self::assertNotNull($this->folders->findOneByAccountAndName($working, 'INBOX'));
        self::assertNull($this->folders->findOneByAccountAndName($failing, 'INBOX'));
    }

    private function createRunner(MailboxClientInterface $client): AccountSyncRunner
    {
        $syncService = new SyncService($client, $this->entityManager, $this->folders, $this->messages, $this->messageCleanup);

        return new AccountSyncRunner($syncService, $this->lockService);
    }

    private function createSession(): FakeMailboxSession
    {
        $session = new FakeMailboxSession();
        $session->addFolder(new RemoteFolder('INBOX', 'INBOX', '/', []), new RemoteFolderStatus(100, 2));
        $session->setMessage('INBOX', new RemoteMessageHeader(
            uid: 1,
            messageId: 'message-1@example.com',
            subject: 'Command Sync',
            fromAddresses: [new RemoteAddress('sender@example.com', 'Sender')],
            toAddresses: [new RemoteAddress('sync@example.com', 'Sync')],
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

    private function createPersistedAccount(string $name = 'Sync Mail', string $email = 'sync@example.com'): Account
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
        $account->setEncryptedPassword($this->encryption->encrypt('sync-password'));
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function runCommand(Command $command, array $arguments = []): CommandTester
    {
        $tester = new CommandTester($command);
        $tester->execute($arguments);

        return $tester;
    }

    private function cleanupDatabase(): void
    {
        $this->connection->executeStatement('DELETE FROM attachment');
        $this->connection->executeStatement('DELETE FROM message');
        $this->connection->executeStatement('DELETE FROM folder');
        $this->connection->executeStatement('DELETE FROM account');
    }
}
