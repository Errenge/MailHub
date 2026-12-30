<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\SeedDemoDataCommand;
use App\Dev\DemoDataSeeder;
use App\Entity\Account;
use App\Enum\AccountStatus;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use App\Repository\AccountRepository;
use App\Repository\AttachmentRepository;
use App\Repository\MessageRepository;
use App\Service\Account\AccountService;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Crypto\EncryptionService;
use App\Service\Mail\MessageHtmlSanitizer;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SeedDemoDataCommandTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private AttachmentRepository $attachmentRepository;
    private AttachmentStorage $attachmentStorage;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->attachmentRepository = $container->get(AttachmentRepository::class);
        $this->attachmentStorage = $container->get(AttachmentStorage::class);
        $this->cleanupFiles();
        $this->cleanupDatabase();
    }

    protected function tearDown(): void
    {
        $this->cleanupFiles();
        $this->cleanupDatabase();
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testSeedCreatesDemoAccountsFoldersMessagesBodiesAndAttachments(): void
    {
        $tester = new CommandTester($this->command('test'));

        $tester->execute([]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Seeded 3 demo accounts, 9 folders, 11 messages, 2 attachments.', $tester->getDisplay());

        $container = self::getContainer();
        $accounts = $container->get(AccountRepository::class);
        self::assertInstanceOf(AccountRepository::class, $accounts);
        $messages = $container->get(MessageRepository::class);
        self::assertInstanceOf(MessageRepository::class, $messages);

        $accountList = $accounts->findAllOrderedByName();
        self::assertCount(3, $accountList);
        self::assertSame(DemoDataSeeder::DEMO_EMAILS, array_map(static fn (Account $account): string => $account->getEmailAddress(), [
            $accounts->findOneBy(['emailAddress' => 'demo.gmx@mailhub.test']) ?? throw new \RuntimeException('Missing demo account.'),
            $accounts->findOneBy(['emailAddress' => 'demo.firma@mailhub.test']) ?? throw new \RuntimeException('Missing demo account.'),
            $accounts->findOneBy(['emailAddress' => 'demo.fehler@mailhub.test']) ?? throw new \RuntimeException('Missing demo account.'),
        ]));

        $errorAccount = $accounts->findOneBy(['emailAddress' => 'demo.fehler@mailhub.test']);
        self::assertInstanceOf(Account::class, $errorAccount);
        self::assertSame(AccountStatus::Error, $errorAccount->getStatus());
        self::assertSame('IMAP_AUTHENTICATION_FAILED', $errorAccount->getLastSyncError());
        $encrypted = $errorAccount->getEncryptedPassword();
        self::assertNotNull($encrypted);
        self::assertStringNotContainsString('demo-only-not-a-real-password', $encrypted);

        self::assertSame(9, $this->connection->fetchOne('SELECT COUNT(*) FROM folder'));
        self::assertSame(11, $this->connection->fetchOne('SELECT COUNT(*) FROM message'));
        self::assertSame(2, $this->connection->fetchOne('SELECT COUNT(*) FROM attachment'));
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM message WHERE body_fetched_at IS NULL'));
        self::assertSame(1, $this->connection->fetchOne('SELECT COUNT(*) FROM message WHERE is_flagged = true'));
        self::assertSame(3, $messages->countUnreadInInbox());
        self::assertSame(5, $messages->countMatching(new \App\Repository\MessageListFilter(inboxOnly: true)));

        $attachments = $this->attachmentRepository;
        $storagePaths = $attachments->findAllStoragePaths();
        self::assertCount(2, $storagePaths);

        foreach ($storagePaths as $storagePath) {
            self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $storagePath);
            self::assertNotNull($this->attachmentStorage->resolveExistingPath($storagePath));
        }

        $listing = $tester->getDisplay();
        self::assertStringNotContainsString('demo-only-not-a-real-password', $listing);
    }

    public function testSeedIsIdempotentAndKeepsNonDemoAccounts(): void
    {
        $realAccount = new Account(
            name: 'Eigenes Konto',
            emailAddress: 'real@example.test',
            provider: MailProvider::Custom,
            imapHost: 'imap.example.test',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.example.test',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
        $this->entityManager->persist($realAccount);
        $this->entityManager->flush();

        $command = $this->command('test');
        $firstRun = new CommandTester($command);
        $firstRun->execute([]);
        self::assertSame(0, $firstRun->getStatusCode());
        $secondRun = new CommandTester($command);
        $secondRun->execute([]);
        self::assertSame(0, $secondRun->getStatusCode());

        $accounts = self::getContainer()->get(AccountRepository::class);
        self::assertInstanceOf(AccountRepository::class, $accounts);
        self::assertCount(4, $accounts->findAllOrderedByName());
        self::assertNotNull($accounts->findOneBy(['emailAddress' => 'real@example.test']));
        self::assertSame(11, $this->connection->fetchOne('SELECT COUNT(*) FROM message'));
        self::assertCount(2, $this->attachmentRepository->findAllStoragePaths());
    }

    public function testCommandRefusesNonDevEnvironments(): void
    {
        $tester = new CommandTester($this->command('prod'));

        $tester->execute([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('dev or test environments', $tester->getDisplay());
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM account'));
    }

    public function testSeederRefusesNonDevEnvironments(): void
    {
        $container = self::getContainer();
        $seeder = new DemoDataSeeder(
            $this->entityManager,
            $container->get(AccountRepository::class),
            $container->get(AccountService::class),
            $container->get(EncryptionService::class),
            $this->attachmentStorage,
            $container->get(MessageHtmlSanitizer::class),
            'prod',
        );

        $this->expectException(\LogicException::class);
        $seeder->seed();
    }

    private function command(string $environment): SeedDemoDataCommand
    {
        $seeder = self::getContainer()->get(DemoDataSeeder::class);
        self::assertInstanceOf(DemoDataSeeder::class, $seeder);

        return new SeedDemoDataCommand($seeder, $environment);
    }

    private function cleanupFiles(): void
    {
        foreach ($this->attachmentRepository->findAllStoragePaths() as $storagePath) {
            $this->attachmentStorage->delete($storagePath);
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
