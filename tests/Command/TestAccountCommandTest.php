<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\TestAccountCommand;
use App\Entity\Account;
use App\Enum\AccountStatus;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use App\Repository\AccountRepository;
use App\Service\Account\AccountConnectionTester;
use App\Service\Crypto\EncryptionService;
use App\Service\Imap\Exception\ImapAuthenticationException;
use App\Service\Imap\Exception\ImapConnectionException;
use App\Service\Imap\Exception\ImapOperationException;
use App\Service\Imap\RemoteFolder;
use App\Tests\Support\FakeMailboxClient;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class TestAccountCommandTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private AccountRepository $accounts;
    private EncryptionService $encryption;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->accounts = $container->get(AccountRepository::class);
        $this->encryption = $container->get(EncryptionService::class);
        $this->connection = $container->get(Connection::class);
        $this->connection->executeStatement('DELETE FROM account');
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM account');
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testSuccessfulConnectionUpdatesStatusAndShowsFolders(): void
    {
        $account = $this->createPersistedAccount();
        $account->setStatus(AccountStatus::Error);
        $account->setLastSyncError('OLD_ERROR');
        $this->entityManager->flush();

        $client = new FakeMailboxClient([
            new RemoteFolder('INBOX', 'INBOX', '/', ['\HasNoChildren']),
            new RemoteFolder('Sent', 'Sent', '/', ['\Sent']),
        ]);
        $tester = $this->runCommand(new TestAccountCommand($this->accounts, new AccountConnectionTester($client, $this->entityManager)), $account->getId()->toRfc4122());

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Connection successful', $tester->getDisplay());
        self::assertStringContainsString('Found 2 folder(s).', $tester->getDisplay());
        self::assertStringContainsString('INBOX', $tester->getDisplay());
        self::assertStringContainsString('\Sent', $tester->getDisplay());
        self::assertStringNotContainsString('test-password', $tester->getDisplay());
        self::assertStringNotContainsString((string) $account->getEncryptedPassword(), $tester->getDisplay());

        $this->entityManager->clear();
        $reloaded = $this->accounts->findOneById($account->getId()->toRfc4122());
        self::assertNotNull($reloaded);
        self::assertSame(AccountStatus::Connected, $reloaded->getStatus());
        self::assertNull($reloaded->getLastSyncError());
    }

    public function testFailedConnectionMarksAccountAsErrorWithoutLeakingSecrets(): void
    {
        $account = $this->createPersistedAccount();
        $client = new FakeMailboxClient(exception: new ImapConnectionException('Could not connect to the IMAP server.'));
        $tester = $this->runCommand(new TestAccountCommand($this->accounts, new AccountConnectionTester($client, $this->entityManager)), $account->getId()->toRfc4122());

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Could not connect to the IMAP server. [IMAP_CONNECTION_FAILED]', $tester->getDisplay());
        self::assertStringNotContainsString('test-password', $tester->getDisplay());
        self::assertStringNotContainsString((string) $account->getEncryptedPassword(), $tester->getDisplay());

        $this->entityManager->clear();
        $reloaded = $this->accounts->findOneById($account->getId()->toRfc4122());
        self::assertNotNull($reloaded);
        self::assertSame(AccountStatus::Error, $reloaded->getStatus());
        self::assertSame('IMAP_CONNECTION_FAILED', $reloaded->getLastSyncError());
    }

    public function testOAuthReconnectFailureKeepsAccountDisconnected(): void
    {
        $account = $this->createPersistedAccount();
        $client = new FakeMailboxClient(
            exception: new ImapAuthenticationException('OAuth authentication failed.', 'OAUTH_RECONNECT_REQUIRED'),
        );
        $tester = $this->runCommand(new TestAccountCommand($this->accounts, new AccountConnectionTester($client, $this->entityManager)), $account->getId()->toRfc4122());

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('[OAUTH_RECONNECT_REQUIRED]', $tester->getDisplay());

        $this->entityManager->clear();
        $reloaded = $this->accounts->findOneById($account->getId()->toRfc4122());
        self::assertNotNull($reloaded);
        self::assertSame(AccountStatus::Disconnected, $reloaded->getStatus());
        self::assertSame('OAUTH_RECONNECT_REQUIRED', $reloaded->getLastSyncError());
    }

    public function testSuccessfulConnectionWithEmptyFolderList(): void
    {
        $account = $this->createPersistedAccount();
        $tester = $this->runCommand(
            new TestAccountCommand($this->accounts, new AccountConnectionTester(new FakeMailboxClient([]), $this->entityManager)),
            $account->getId()->toRfc4122(),
        );

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Found 0 folder(s).', $tester->getDisplay());
        self::assertStringNotContainsString('Flags', $tester->getDisplay());

        $this->entityManager->clear();
        $reloaded = $this->accounts->findOneById($account->getId()->toRfc4122());
        self::assertNotNull($reloaded);
        self::assertSame(AccountStatus::Connected, $reloaded->getStatus());
    }

    public function testFailedFolderListMarksAccountAsError(): void
    {
        $account = $this->createPersistedAccount();
        $client = new FakeMailboxClient(
            exception: new ImapOperationException('Could not retrieve IMAP folders.', 'IMAP_FOLDER_LIST_FAILED'),
        );
        $tester = $this->runCommand(new TestAccountCommand($this->accounts, new AccountConnectionTester($client, $this->entityManager)), $account->getId()->toRfc4122());

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('[IMAP_FOLDER_LIST_FAILED]', $tester->getDisplay());

        $this->entityManager->clear();
        $reloaded = $this->accounts->findOneById($account->getId()->toRfc4122());
        self::assertNotNull($reloaded);
        self::assertSame(AccountStatus::Error, $reloaded->getStatus());
        self::assertSame('IMAP_FOLDER_LIST_FAILED', $reloaded->getLastSyncError());
    }

    public function testRejectsInvalidOrUnknownAccountId(): void
    {
        $command = new TestAccountCommand($this->accounts, new AccountConnectionTester(new FakeMailboxClient(), $this->entityManager));

        $empty = $this->runCommand($command, '   ');
        self::assertSame(Command::FAILURE, $empty->getStatusCode());
        self::assertStringContainsString('Please provide an account UUID.', $empty->getDisplay());

        $unknown = $this->runCommand($command, '01900000-0000-7000-8000-000000000000');
        self::assertSame(Command::FAILURE, $unknown->getStatusCode());
        self::assertStringContainsString('Account not found.', $unknown->getDisplay());

        $invalid = $this->runCommand($command, 'not-a-uuid');
        self::assertSame(Command::FAILURE, $invalid->getStatusCode());
        self::assertStringContainsString('Account not found.', $invalid->getDisplay());
    }

    private function createPersistedAccount(): Account
    {
        $account = new Account(
            name: 'Test Mail',
            emailAddress: 'test@example.com',
            provider: MailProvider::Gmx,
            imapHost: 'imap.gmx.net',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmx.net',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
        $account->setEncryptedPassword($this->encryption->encrypt('test-password'));
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    private function runCommand(Command $command, string $id): CommandTester
    {
        $tester = new CommandTester($command);
        $tester->execute(['id' => $id]);

        return $tester;
    }
}
