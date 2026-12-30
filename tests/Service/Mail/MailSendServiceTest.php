<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Entity\Account;
use App\Entity\Folder;
use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Enum\SpecialFolderRole;
use App\Enum\TlsMode;
use App\Repository\FolderRepository;
use App\Service\Attachment\AttachmentFilenameSanitizer;
use App\Service\Crypto\EncryptionService;
use App\Service\Imap\Exception\ImapConnectionException;
use App\Service\Imap\Exception\ImapOperationException;
use App\Service\Mail\Attachment\MailAttachmentInput;
use App\Service\Mail\Attachment\MailAttachmentValidator;
use App\Service\Mail\Attachment\OutgoingAttachmentStorage;
use App\Service\Mail\Exception\MailSendException;
use App\Service\Mail\MailDraft;
use App\Service\Mail\MailHtmlBuilder;
use App\Service\Mail\MailSendService;
use App\Service\Mail\MessageHtmlSanitizer;
use App\Service\OAuth\Exception\OAuthReconnectRequiredException;
use App\Service\OAuth\Exception\OAuthTransientException;
use App\Tests\Support\FakeMailboxClient;
use App\Tests\Support\FakeMailboxSession;
use App\Tests\Support\FakeOAuthAccessTokenProvider;
use App\Tests\Support\FakeSmtpTransport;
use App\Tests\Support\FakeSmtpTransportFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final class MailSendServiceTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private FolderRepository $folders;
    private EncryptionService $encryption;
    private Connection $connection;
    private RateLimiterFactory $sendLimiter;
    private string $baseDirectory;
    private string $storageDirectory;
    private Account $account;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->folders = $container->get(FolderRepository::class);
        $this->encryption = $container->get(EncryptionService::class);
        $this->connection = $container->get(Connection::class);
        $this->sendLimiter = $container->get('limiter.mail_send');
        $this->baseDirectory = sys_get_temp_dir().'/mailhub-send-test-'.bin2hex(random_bytes(8));
        $this->storageDirectory = $this->baseDirectory.'/mail-attachments';
        mkdir($this->baseDirectory.'/inputs', 0700, true);
        $this->cleanupDatabase();
        $this->account = $this->createAccount();
        $this->createSentFolder($this->account);
        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->baseDirectory);
        $this->cleanupDatabase();
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testSendsMessageWithHeadersThreadingReplyToAttachmentsAndAppendsToSent(): void
    {
        $transport = new FakeSmtpTransport();
        $session = new FakeMailboxSession();
        $factory = new FakeSmtpTransportFactory($transport);
        $service = $this->createService($transport, $session, $factory);
        $attachmentPath = $this->writeInputFile('notiz.txt', 'Attachment content');

        $result = $service->send($this->account, new MailDraft(
            to: ['recipient@example.com'],
            cc: ['copy@example.com'],
            bcc: ['hidden@example.com'],
            subject: 'Angebot',
            text: "Hallo <Welt>\nZeile 2",
            replyTo: ['reply@example.com'],
            inReplyTo: '<parent@example.com>',
            references: ['root@example.com'],
            attachments: [new MailAttachmentInput($attachmentPath, 'notiz.txt')],
        ));

        self::assertSame('Sent', $result->sentFolderPath);
        self::assertNull($result->appendErrorCode);
        self::assertTrue($result->wasSavedToSent());
        self::assertNotSame('', $result->messageId);
        self::assertSame(1, $factory->calls);
        self::assertSame('smtp-secret-password', $factory->lastPassword);
        self::assertSame(1, $transport->attempts);
        self::assertCount(1, $transport->sent);

        $sent = $transport->sent[0];
        $raw = $sent['raw'];
        self::assertSame(\strlen($raw), $result->sizeBytes);
        self::assertStringContainsString('Message-ID: <'.$result->messageId.'>', $raw);
        self::assertStringContainsString('From: Work Mail <work@example.com>', $raw);
        self::assertStringContainsString('To: recipient@example.com', $raw);
        self::assertStringContainsString('Cc: copy@example.com', $raw);
        self::assertStringContainsString('Reply-To: reply@example.com', $raw);
        self::assertStringContainsString('In-Reply-To: <parent@example.com>', $raw);
        self::assertStringContainsString('References:', $raw);
        self::assertStringContainsString('root@example.com', $raw);
        self::assertStringContainsString('parent@example.com', $raw);
        self::assertStringContainsString('Date:', $raw);
        self::assertStringContainsString('MIME-Version: 1.0', $raw);
        self::assertStringContainsString('multipart/mixed', $raw);
        self::assertStringContainsString('multipart/alternative', $raw);
        self::assertStringContainsString('text/plain', $raw);
        self::assertStringContainsString('text/html', $raw);
        self::assertStringContainsString('notiz.txt', $raw);
        self::assertStringContainsString('Content-Disposition: attachment', $raw);
        self::assertStringContainsString(base64_encode('Attachment content'), $raw);
        self::assertStringNotContainsString('Bcc:', $raw);
        self::assertStringNotContainsString('hidden@example.com', $raw);
        self::assertStringContainsString('Hallo', $raw);

        self::assertSame('work@example.com', $sent['envelope']->getSender()->getAddress());
        $recipients = array_map(
            static fn (\Symfony\Component\Mime\Address $address): string => $address->getAddress(),
            $sent['envelope']->getRecipients(),
        );
        self::assertContains('recipient@example.com', $recipients);
        self::assertContains('copy@example.com', $recipients);
        self::assertContains('hidden@example.com', $recipients);

        self::assertCount(1, $session->actionCalls);
        self::assertSame('append', $session->actionCalls[0]['action']);
        self::assertSame('Sent', $session->actionCalls[0]['path']);
        self::assertSame($raw, $session->actionCalls[0]['message']);
        self::assertSame(['\\Seen'], $session->actionCalls[0]['flags']);
        self::assertTrue($session->closed);
        self::assertSame([], (new OutgoingAttachmentStorage($this->storageDirectory))->listStoredFiles());
        self::assertFileExists($attachmentPath);
    }

    public function testCustomHtmlIsSanitizedAndPlainTextDerivedWhenMissing(): void
    {
        $transport = new FakeSmtpTransport();
        $service = $this->createService($transport, new FakeMailboxSession());

        $service->send($this->account, new MailDraft(
            to: ['recipient@example.com'],
            subject: 'HTML',
            text: '',
            html: '<p>Hallo</p><script>alert(1)</script><img src="https://tracker.example/x">',
        ));

        $raw = $transport->sent[0]['raw'];
        self::assertStringContainsString('Hallo', $raw);
        self::assertStringContainsString('multipart/alternative', $raw);
        self::assertStringContainsString('text/plain', $raw);
        self::assertStringContainsString('text/html', $raw);
        self::assertStringNotContainsString('alert(1)', $raw);
        self::assertStringNotContainsString('tracker.example', $raw);
        self::assertStringNotContainsString('<script', $raw);
    }

    public function testAttachmentValidationFailureCleansStoredFilesAndDoesNotSend(): void
    {
        $transport = new FakeSmtpTransport();
        $factory = new FakeSmtpTransportFactory($transport);
        $service = $this->createService($transport, new FakeMailboxSession(), $factory);
        $validPath = $this->writeInputFile('valid.txt', 'content');
        $invalidPath = $this->writeInputFile('page.html', '<html><body>bad</body></html>');

        $this->assertMailSendError('MAIL_ATTACHMENT_TYPE_NOT_ALLOWED', fn () => $service->send($this->account, new MailDraft(
            to: ['recipient@example.com'],
            subject: 'Attachments',
            text: 'Text',
            attachments: [
                new MailAttachmentInput($validPath, 'valid.txt'),
                new MailAttachmentInput($invalidPath, 'page.html'),
            ],
        )));

        self::assertSame(0, $transport->attempts);
        self::assertSame(0, $factory->calls);
        self::assertSame([], (new OutgoingAttachmentStorage($this->storageDirectory))->listStoredFiles());
        self::assertFileExists($validPath);
        self::assertFileExists($invalidPath);
    }

    public function testMessageSizeLimitRejectsBeforeSmtpAndCleansAttachments(): void
    {
        $transport = new FakeSmtpTransport();
        $factory = new FakeSmtpTransportFactory($transport);
        $service = $this->createService($transport, new FakeMailboxSession(), $factory, maxMessageBytes: 500);
        $attachmentPath = $this->writeInputFile('note.txt', 'small');

        $this->assertMailSendError('MAIL_SEND_MESSAGE_TOO_LARGE', fn () => $service->send($this->account, new MailDraft(
            to: ['recipient@example.com'],
            subject: 'Too large',
            text: str_repeat('A', 1000),
            attachments: [new MailAttachmentInput($attachmentPath, 'note.txt')],
        )));

        self::assertSame(0, $transport->attempts);
        self::assertSame(0, $factory->calls);
        self::assertSame([], (new OutgoingAttachmentStorage($this->storageDirectory))->listStoredFiles());
    }

    public function testRateLimitIsPerAccountAndRejectsWithoutSending(): void
    {
        $transport = new FakeSmtpTransport();
        $factory = new FakeSmtpTransportFactory($transport);
        $service = $this->createService($transport, new FakeMailboxSession(), $factory);
        $otherAccount = $this->createAccount('other@example.com');
        $this->createSentFolder($otherAccount);
        $this->entityManager->flush();
        $attachmentPath = $this->writeInputFile('note.txt', 'small');
        $this->sendLimiter->create('mail-send:'.$this->account->getId()->toRfc4122())->consume(10);

        $this->assertMailSendError('MAIL_SEND_RATE_LIMITED', fn () => $service->send($this->account, new MailDraft(
            to: ['recipient@example.com'],
            subject: 'Limited',
            text: 'Text',
            attachments: [new MailAttachmentInput($attachmentPath, 'note.txt')],
        )));
        self::assertSame(0, $transport->attempts);
        self::assertSame(0, $factory->calls);
        self::assertSame([], (new OutgoingAttachmentStorage($this->storageDirectory))->listStoredFiles());

        $result = $service->send($otherAccount, new MailDraft(
            to: ['recipient@example.com'],
            subject: 'Other account',
            text: 'Text',
        ));
        self::assertTrue($result->wasSavedToSent());
        self::assertSame(1, $transport->attempts);
        self::assertSame(1, $factory->calls);
    }

    public function testInvalidDraftInputsAreRejectedBeforeSmtp(): void
    {
        $transport = new FakeSmtpTransport();
        $factory = new FakeSmtpTransportFactory($transport);
        $service = $this->createService($transport, new FakeMailboxSession(), $factory);

        $this->assertMailSendError('MAIL_SEND_NO_RECIPIENTS', fn () => $service->send($this->account, new MailDraft(
            to: [],
            subject: 'No recipient',
            text: 'Text',
        )));
        $this->assertMailSendError('MAIL_SEND_INVALID_ADDRESS', fn () => $service->send($this->account, new MailDraft(
            to: ['not-an-email'],
            subject: 'Bad recipient',
            text: 'Text',
        )));
        $this->assertMailSendError('MAIL_SEND_EMPTY_BODY', fn () => $service->send($this->account, new MailDraft(
            to: ['recipient@example.com'],
            subject: 'Empty',
            text: '   ',
        )));
        $this->assertMailSendError('MAIL_SEND_INVALID_SUBJECT', fn () => $service->send($this->account, new MailDraft(
            to: ['recipient@example.com'],
            subject: "Bad\r\nBcc: injected@example.com",
            text: 'Text',
        )));
        $this->assertMailSendError('MAIL_SEND_INVALID_THREADING_HEADER', fn () => $service->send($this->account, new MailDraft(
            to: ['recipient@example.com'],
            subject: 'Threading',
            text: 'Text',
            inReplyTo: 'not a valid id',
        )));

        self::assertSame(0, $transport->attempts);
        self::assertSame(0, $factory->calls);
    }

    public function testOAuthAccountSendsWithAccessTokenAndAppendsToSent(): void
    {
        $transport = new FakeSmtpTransport();
        $session = new FakeMailboxSession();
        $factory = new FakeSmtpTransportFactory($transport);
        $oauthTokens = new FakeOAuthAccessTokenProvider();
        $oauthTokens->token = 'oauth-access-token';
        $service = $this->createService($transport, $session, $factory, oauthTokens: $oauthTokens);
        $account = $this->createOAuthAccount();
        $this->createSentFolder($account);
        $this->entityManager->flush();

        $result = $service->send($account, new MailDraft(
            to: ['recipient@example.com'],
            subject: 'OAuth send',
            text: 'Text',
        ));

        self::assertTrue($result->wasSavedToSent());
        self::assertSame(1, $oauthTokens->calls);
        self::assertSame($account, $oauthTokens->lastAccount);
        self::assertSame(1, $factory->calls);
        self::assertSame($account, $factory->lastAccount);
        self::assertSame('oauth-access-token', $factory->lastPassword);
        self::assertSame(1, $transport->attempts);
        self::assertCount(1, $session->actionCalls);
    }

    public function testOAuthCredentialErrorsAreMappedWithoutSmtp(): void
    {
        $transport = new FakeSmtpTransport();
        $factory = new FakeSmtpTransportFactory($transport);
        $oauthTokens = new FakeOAuthAccessTokenProvider();
        $service = $this->createService($transport, new FakeMailboxSession(), $factory, oauthTokens: $oauthTokens);
        $account = $this->createOAuthAccount();
        $this->createSentFolder($account);
        $this->entityManager->flush();
        $draft = new MailDraft(to: ['recipient@example.com'], subject: 'OAuth error', text: 'Text');

        $oauthTokens->exception = new OAuthReconnectRequiredException();
        $this->assertMailSendError('OAUTH_RECONNECT_REQUIRED', static fn () => $service->send($account, $draft));

        $oauthTokens->exception = new OAuthTransientException('OAuth token refresh failed.', 'OAUTH_REFRESH_BACKOFF');
        $this->assertMailSendError('OAUTH_REFRESH_BACKOFF', static fn () => $service->send($account, $draft));

        self::assertSame(2, $oauthTokens->calls);
        self::assertSame(0, $transport->attempts);
        self::assertSame(0, $factory->calls);
    }

    public function testCredentialErrorsAreMappedWithoutSmtp(): void
    {
        $transport = new FakeSmtpTransport();
        $factory = new FakeSmtpTransportFactory($transport);
        $missingAccount = $this->createAccount('missing@example.com', null);
        $invalidAccount = $this->createAccount('invalid@example.com', null);
        $invalidAccount->setEncryptedPassword('not-valid-base64');
        $this->entityManager->flush();

        $service = $this->createService($transport, new FakeMailboxSession(), $factory);
        $draft = new MailDraft(to: ['recipient@example.com'], subject: 'Credentials', text: 'Text');

        $this->assertMailSendError('MAIL_SEND_CREDENTIALS_MISSING', static fn () => $service->send($missingAccount, $draft));
        $this->assertMailSendError('MAIL_SEND_CREDENTIALS_INVALID', static fn () => $service->send($invalidAccount, $draft));
        self::assertSame(0, $transport->attempts);
        self::assertSame(0, $factory->calls);
    }

    public function testSmtpFailureReportsGenericErrorWithoutSecretsAndDoesNotAppend(): void
    {
        $transport = new FakeSmtpTransport();
        $transport->failure = new TransportException('535 auth failed for smtp-secret-password body-marker');
        $session = new FakeMailboxSession();
        $service = $this->createService($transport, $session);
        $attachmentPath = $this->writeInputFile('note.txt', 'secret attachment');

        try {
            $service->send($this->account, new MailDraft(
                to: ['recipient@example.com'],
                subject: 'Failure',
                text: 'body-marker',
                attachments: [new MailAttachmentInput($attachmentPath, 'note.txt')],
            ));
            self::fail('Expected MailSendException.');
        } catch (MailSendException $exception) {
            self::assertSame('MAIL_SEND_SMTP_FAILED', $exception->getErrorCode());
            self::assertSame('Could not send email via SMTP.', $exception->getMessage());
            self::assertStringNotContainsString('smtp-secret-password', $exception->getMessage());
            self::assertStringNotContainsString('body-marker', $exception->getMessage());
            self::assertInstanceOf(TransportException::class, $exception->getPrevious());
        }

        self::assertSame(1, $transport->attempts);
        self::assertSame([], $session->actionCalls);
        self::assertFalse($session->closed);
        self::assertSame([], (new OutgoingAttachmentStorage($this->storageDirectory))->listStoredFiles());
    }

    public function testAppendFailureIsReportedSeparatelyWithoutResending(): void
    {
        $transport = new FakeSmtpTransport();
        $session = new FakeMailboxSession();
        $session->actionFailure = new ImapOperationException('raw append failure', 'IMAP_APPEND_FAILED');
        $session->failAction = 'append';
        $service = $this->createService($transport, $session);
        $attachmentPath = $this->writeInputFile('note.txt', 'attachment');

        $result = $service->send($this->account, new MailDraft(
            to: ['recipient@example.com'],
            subject: 'Append failure',
            text: 'Text',
            attachments: [new MailAttachmentInput($attachmentPath, 'note.txt')],
        ));

        self::assertSame('Sent', $result->sentFolderPath);
        self::assertSame('IMAP_APPEND_FAILED', $result->appendErrorCode);
        self::assertFalse($result->wasSavedToSent());
        self::assertSame(1, $transport->attempts);
        self::assertCount(1, $transport->sent);
        self::assertCount(1, $session->actionCalls);
        self::assertTrue($session->closed);
        self::assertSame([], (new OutgoingAttachmentStorage($this->storageDirectory))->listStoredFiles());
    }

    public function testAppendConnectionFailureIsReportedSeparately(): void
    {
        $transport = new FakeSmtpTransport();
        $session = new FakeMailboxSession();
        $client = new FakeMailboxClient(session: $session, exception: new ImapConnectionException('offline', 'IMAP_CONNECTION_FAILED'));
        $service = $this->createService($transport, $session, client: $client);

        $result = $service->send($this->account, new MailDraft(
            to: ['recipient@example.com'],
            subject: 'Append connection failure',
            text: 'Text',
        ));

        self::assertSame('Sent', $result->sentFolderPath);
        self::assertSame('IMAP_CONNECTION_FAILED', $result->appendErrorCode);
        self::assertFalse($result->wasSavedToSent());
        self::assertSame(1, $transport->attempts);
        self::assertCount(1, $transport->sent);
    }

    public function testMissingSentFolderIsReportedSeparately(): void
    {
        $transport = new FakeSmtpTransport();
        $session = new FakeMailboxSession();
        $accountWithoutSent = $this->createAccount('no-sent@example.com');
        $this->entityManager->flush();
        $service = $this->createService($transport, $session);

        $result = $service->send($accountWithoutSent, new MailDraft(
            to: ['recipient@example.com'],
            subject: 'No Sent folder',
            text: 'Text',
        ));

        self::assertNull($result->sentFolderPath);
        self::assertSame('MAIL_SEND_SENT_FOLDER_NOT_FOUND', $result->appendErrorCode);
        self::assertFalse($result->wasSavedToSent());
        self::assertSame(1, $transport->attempts);
        self::assertSame([], $session->actionCalls);
    }

    private function createService(
        FakeSmtpTransport $transport,
        FakeMailboxSession $session,
        ?FakeSmtpTransportFactory $factory = null,
        ?int $maxAttachmentBytes = null,
        ?int $maxTotalBytes = null,
        ?int $maxMessageBytes = null,
        ?FakeMailboxClient $client = null,
        ?FakeOAuthAccessTokenProvider $oauthTokens = null,
    ): MailSendService {
        return new MailSendService(
            $this->encryption,
            $factory ?? new FakeSmtpTransportFactory($transport),
            $client ?? new FakeMailboxClient(session: $session),
            $this->folders,
            new MailAttachmentValidator(
                new AttachmentFilenameSanitizer(),
                $maxAttachmentBytes ?? 100000,
                $maxTotalBytes ?? 200000,
            ),
            new OutgoingAttachmentStorage($this->storageDirectory),
            new MailHtmlBuilder(),
            new MessageHtmlSanitizer(),
            $this->sendLimiter,
            $maxMessageBytes ?? 300000,
            $oauthTokens,
        );
    }

    private function assertMailSendError(string $expectedCode, callable $action): void
    {
        try {
            $action();
            self::fail('Expected MailSendException.');
        } catch (MailSendException $exception) {
            self::assertSame($expectedCode, $exception->getErrorCode());
        }
    }

    private function createAccount(string $emailAddress = 'work@example.com', ?string $password = 'smtp-secret-password'): Account
    {
        $account = new Account(
            name: 'Work Mail',
            emailAddress: $emailAddress,
            provider: MailProvider::Gmx,
            imapHost: 'imap.example.com',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.example.com',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
            authType: AuthType::Password,
        );

        if (null !== $password) {
            $account->setEncryptedPassword($this->encryption->encrypt($password));
        }

        $this->entityManager->persist($account);

        return $account;
    }

    private function createSentFolder(Account $account): Folder
    {
        $folder = new Folder($account, 'Sent', '/', SpecialFolderRole::Sent);
        $this->entityManager->persist($folder);

        return $folder;
    }

    private function createOAuthAccount(string $emailAddress = 'oauth@example.com'): Account
    {
        $account = new Account(
            name: 'OAuth Mail',
            emailAddress: $emailAddress,
            provider: MailProvider::Gmail,
            imapHost: 'imap.gmail.com',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmail.com',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
            authType: AuthType::OAuth2,
        );
        $this->entityManager->persist($account);

        return $account;
    }

    private function writeInputFile(string $name, string $contents): string
    {
        $path = $this->baseDirectory.'/inputs/'.bin2hex(random_bytes(4)).'-'.$name;
        file_put_contents($path, $contents);

        return $path;
    }

    private function cleanupDatabase(): void
    {
        $this->connection->executeStatement('DELETE FROM attachment');
        $this->connection->executeStatement('DELETE FROM message');
        $this->connection->executeStatement('DELETE FROM folder');
        $this->connection->executeStatement('DELETE FROM account');
        $rateLimiterPool = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterPool);
        $rateLimiterPool->clear();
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
