<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\SendMailCommand;
use App\Entity\Account;
use App\Entity\Folder;
use App\Enum\MailProvider;
use App\Enum\SpecialFolderRole;
use App\Enum\TlsMode;
use App\Service\Crypto\EncryptionService;
use App\Service\Imap\Exception\ImapOperationException;
use App\Service\Imap\ImapEngineMailboxClient;
use App\Service\Mail\Attachment\OutgoingAttachmentStorage;
use App\Service\Mail\SmtpTransportFactory;
use App\Tests\Support\FakeMailboxClient;
use App\Tests\Support\FakeMailboxSession;
use App\Tests\Support\FakeSmtpTransport;
use App\Tests\Support\FakeSmtpTransportFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mailer\Exception\TransportException;

final class SendMailCommandTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private EncryptionService $encryption;
    private Connection $connection;
    private OutgoingAttachmentStorage $attachmentStorage;
    private string $tempDirectory;
    private Account $account;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->encryption = $container->get(EncryptionService::class);
        $this->connection = $container->get(Connection::class);
        $this->attachmentStorage = $container->get(OutgoingAttachmentStorage::class);
        $this->tempDirectory = sys_get_temp_dir().'/mailhub-send-command-test-'.bin2hex(random_bytes(8));
        mkdir($this->tempDirectory, 0700, true);
        $this->cleanup();
        $this->account = $this->createPersistedAccount();
        $sent = new Folder($this->account, 'Sent', '/', SpecialFolderRole::Sent);
        $this->entityManager->persist($sent);
        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDirectory);
        $this->cleanup();
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testSendsMailWithOptionsAttachmentsThreadingAndAppendsToSent(): void
    {
        $transport = new FakeSmtpTransport();
        $session = new FakeMailboxSession();
        $tester = $this->runCommand($transport, $session, [
            'account' => $this->account->getId()->toRfc4122(),
            '--to' => ['recipient@example.com', 'second@example.com', '"Doe, John" <john@example.com>'],
            '--cc' => ['copy@example.com'],
            '--reply-to' => ['reply@example.com'],
            '--subject' => 'Command Subject',
            '--text-file' => $this->writeFile('body.txt', "Command body marker\nZeile 2"),
            '--attach' => [$this->writeFile('daten.txt', 'Attachment marker')],
            '--in-reply-to' => 'parent@example.com',
            '--reference' => ['root@example.com'],
        ]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Email sent (Message-ID: <', $tester->getDisplay());
        self::assertStringNotContainsString('saving to the Sent folder failed', $tester->getDisplay());
        self::assertStringNotContainsString('smtp-secret-password', $tester->getDisplay());
        self::assertStringNotContainsString((string) $this->account->getEncryptedPassword(), $tester->getDisplay());
        self::assertStringNotContainsString('Command body marker', $tester->getDisplay());
        self::assertStringNotContainsString('Attachment marker', $tester->getDisplay());

        self::assertSame(1, $transport->attempts);
        self::assertCount(1, $transport->sent);
        $raw = $transport->sent[0]['raw'];
        $unfolded = str_replace("\r\n ", ' ', $raw);
        self::assertStringContainsString('To: recipient@example.com, second@example.com, "Doe, John" <john@example.com>', $unfolded);
        self::assertStringContainsString('Cc: copy@example.com', $raw);
        self::assertStringContainsString('Reply-To: reply@example.com', $raw);
        self::assertStringContainsString('In-Reply-To: <parent@example.com>', $raw);
        self::assertStringContainsString('root@example.com', $raw);
        self::assertStringContainsString('Command body marker', $raw);
        self::assertStringContainsString('daten.txt', $raw);
        self::assertStringContainsString(base64_encode('Attachment marker'), $raw);
        self::assertSame('work@example.com', $transport->sent[0]['envelope']->getSender()->getAddress());
        self::assertCount(4, $transport->sent[0]['envelope']->getRecipients());

        self::assertCount(1, $session->actionCalls);
        self::assertSame('append', $session->actionCalls[0]['action']);
        self::assertSame($raw, $session->actionCalls[0]['message']);
        self::assertSame([], $this->attachmentStorage->listStoredFiles());
    }

    public function testAppendFailureIsReportedAsWarningButCommandSucceeds(): void
    {
        $transport = new FakeSmtpTransport();
        $session = new FakeMailboxSession();
        $session->actionFailure = new ImapOperationException('append failed', 'IMAP_APPEND_FAILED');
        $session->failAction = 'append';
        $tester = $this->runCommand($transport, $session, [
            'account' => $this->account->getId()->toRfc4122(),
            '--to' => ['recipient@example.com'],
            '--subject' => 'Append failure',
            '--text' => 'Hallo',
        ]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Email sent (Message-ID: <', $tester->getDisplay());
        self::assertStringContainsString('Email was sent, but saving to the Sent folder failed', $tester->getDisplay());
        self::assertStringContainsString('[IMAP_APPEND_FAILED]', $tester->getDisplay());
        self::assertSame(1, $transport->attempts);
        self::assertCount(1, $session->actionCalls);
    }

    public function testSmtpFailureReturnsFailureWithoutLeakingSecretsOrContent(): void
    {
        $transport = new FakeSmtpTransport();
        $transport->failure = new TransportException('535 raw secret smtp-secret-password body marker');
        $session = new FakeMailboxSession();
        $tester = $this->runCommand($transport, $session, [
            'account' => $this->account->getId()->toRfc4122(),
            '--to' => ['recipient@example.com'],
            '--subject' => 'Failure',
            '--text' => 'body marker',
            '--attach' => [$this->writeFile('notiz.txt', 'attachment marker')],
        ]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Could not send email via SMTP. [MAIL_SEND_SMTP_FAILED]', $tester->getDisplay());
        self::assertStringNotContainsString('raw secret', $tester->getDisplay());
        self::assertStringNotContainsString('smtp-secret-password', $tester->getDisplay());
        self::assertStringNotContainsString('body marker', $tester->getDisplay());
        self::assertStringNotContainsString('attachment marker', $tester->getDisplay());
        self::assertSame(1, $transport->attempts);
        self::assertSame([], $session->actionCalls);
        self::assertSame([], $this->attachmentStorage->listStoredFiles());
    }

    public function testAttachmentValidationFailureReturnsFailureWithoutSending(): void
    {
        $transport = new FakeSmtpTransport();
        $session = new FakeMailboxSession();
        $tester = $this->runCommand($transport, $session, [
            'account' => $this->account->getId()->toRfc4122(),
            '--to' => ['recipient@example.com'],
            '--subject' => 'Bad attachment',
            '--text' => 'Text',
            '--attach' => [$this->writeFile('page.html', '<html><body>bad</body></html>')],
        ]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Attachment type is not allowed. [MAIL_ATTACHMENT_TYPE_NOT_ALLOWED]', $tester->getDisplay());
        self::assertSame(0, $transport->attempts);
        self::assertSame([], $session->actionCalls);
        self::assertSame([], $this->attachmentStorage->listStoredFiles());
    }

    public function testMissingAccountAndInvalidOptionsReturnFailure(): void
    {
        $transport = new FakeSmtpTransport();
        $session = new FakeMailboxSession();
        $tester = $this->createTester($transport, $session);

        $tester->execute([
            'account' => '01900000-0000-7000-8000-000000000000',
            '--to' => ['recipient@example.com'],
            '--subject' => 'Subject',
            '--text' => 'Text',
        ]);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Account not found.', $tester->getDisplay());

        $tester->execute([
            'account' => $this->account->getId()->toRfc4122(),
            '--to' => ['recipient@example.com'],
            '--text' => 'Text',
        ]);
        self::assertSame(Command::FAILURE, $tester->getStatusCode());

        $tester->execute([
            'account' => $this->account->getId()->toRfc4122(),
            '--to' => ['recipient@example.com'],
            '--subject' => 'Subject',
        ]);
        self::assertNotSame(Command::SUCCESS, $tester->getStatusCode());

        $tester->execute([
            'account' => $this->account->getId()->toRfc4122(),
            '--to' => ['recipient@example.com'],
            '--subject' => 'Subject',
            '--text' => 'Text',
            '--text-file' => $this->writeFile('body.txt', 'File body'),
        ]);
        self::assertNotSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertSame(0, $transport->attempts);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function runCommand(FakeSmtpTransport $transport, FakeMailboxSession $session, array $input): CommandTester
    {
        $tester = $this->createTester($transport, $session);
        $tester->execute($input);

        return $tester;
    }

    private function createTester(FakeSmtpTransport $transport, FakeMailboxSession $session): CommandTester
    {
        $container = self::getContainer();
        $container->set(SmtpTransportFactory::class, new FakeSmtpTransportFactory($transport));
        $container->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));
        $command = $container->get(SendMailCommand::class);
        self::assertInstanceOf(SendMailCommand::class, $command);

        return new CommandTester($command);
    }

    private function createPersistedAccount(): Account
    {
        $account = new Account(
            name: 'Work Mail',
            emailAddress: 'work@example.com',
            provider: MailProvider::Gmx,
            imapHost: 'imap.example.com',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.example.com',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
        $account->setEncryptedPassword($this->encryption->encrypt('smtp-secret-password'));
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    private function writeFile(string $name, string $contents): string
    {
        $path = $this->tempDirectory.'/'.bin2hex(random_bytes(4)).'-'.$name;
        file_put_contents($path, $contents);

        return $path;
    }

    private function cleanup(): void
    {
        $this->connection->executeStatement('DELETE FROM attachment');
        $this->connection->executeStatement('DELETE FROM message');
        $this->connection->executeStatement('DELETE FROM folder');
        $this->connection->executeStatement('DELETE FROM account');
        $rateLimiterPool = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterPool);
        $rateLimiterPool->clear();

        foreach ($this->attachmentStorage->listStoredFiles() as $storagePath) {
            $this->attachmentStorage->delete($storagePath);
        }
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
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }

        rmdir($directory);
    }
}
