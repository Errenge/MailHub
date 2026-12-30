<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Entity\Account;
use App\Entity\Folder;
use App\Entity\Message;
use App\Enum\MailProvider;
use App\Enum\SpecialFolderRole;
use App\Enum\TlsMode;
use App\Repository\AttachmentRepository;
use App\Repository\MessageRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Imap\Exception\ImapOperationException;
use App\Service\Imap\ImapEngineMailboxClient;
use App\Service\Imap\RemoteAttachment;
use App\Service\Imap\RemoteMessage;
use App\Service\Mail\MessageContentLoader;
use App\Tests\Support\FakeMailboxClient;
use App\Tests\Support\FakeMailboxSession;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class MessageContentLoaderTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private AttachmentStorage $attachmentStorage;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->attachmentStorage = $container->get(AttachmentStorage::class);
        $this->cleanupDatabase();
    }

    protected function tearDown(): void
    {
        $attachmentRepository = self::getContainer()->get(AttachmentRepository::class);
        self::assertInstanceOf(AttachmentRepository::class, $attachmentRepository);

        foreach ($attachmentRepository->findAllStoragePaths() as $storagePath) {
            $this->attachmentStorage->delete($storagePath);
        }

        $this->cleanupDatabase();
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testLoadFetchesBodyAndAttachmentsSanitizesHtmlAndCachesOnce(): void
    {
        $message = $this->createMessage();
        $session = new FakeMailboxSession();
        $session->setRemoteMessage('INBOX', 7, new RemoteMessage(
            text: 'Hallo Welt',
            html: '<p>Hallo <script>alert(1)</script><img src="https://tracker.example/pixel.png"><a href="https://example.com">Link</a></p>',
            attachments: [
                new RemoteAttachment('Bericht.PDF', 'application/pdf', 'cid-1', false, 'PDF-DATA'),
            ],
        ));
        self::getContainer()->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));
        $loader = $this->loader();

        $loader->load($message);

        self::assertSame(1, $session->fetchMessageCalls);
        self::assertTrue($session->closed);
        $this->entityManager->clear();
        $reloaded = self::getContainer()->get(MessageRepository::class)->findOneById($message->getId()->toRfc4122());
        self::assertInstanceOf(Message::class, $reloaded);
        self::assertNotNull($reloaded->getBodyFetchedAt());
        self::assertSame('Hallo Welt', $reloaded->getBodyText());
        self::assertStringContainsString('<p>Hallo', (string) $reloaded->getBodyHtml());
        self::assertStringContainsString('Link', (string) $reloaded->getBodyHtml());
        self::assertStringNotContainsString('<script', (string) $reloaded->getBodyHtml());
        self::assertStringNotContainsString('tracker.example', (string) $reloaded->getBodyHtml());
        self::assertSame('Hallo Welt', $reloaded->getSnippet());

        $attachmentRepository = self::getContainer()->get(AttachmentRepository::class);
        self::assertInstanceOf(AttachmentRepository::class, $attachmentRepository);
        $attachments = $attachmentRepository->findByMessage($reloaded);
        self::assertCount(1, $attachments);
        $attachment = $attachments[0];
        self::assertSame('Bericht.PDF', $attachment->getFileName());
        self::assertSame('application/pdf', $attachment->getMimeType());
        self::assertSame(8, $attachment->getSize());
        self::assertSame('cid-1', $attachment->getContentId());
        self::assertFalse($attachment->isInline());
        $storagePath = $attachment->getStoragePath();
        self::assertNotNull($storagePath);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $storagePath);
        $filePath = $this->attachmentStorage->resolveExistingPath($storagePath);
        self::assertNotNull($filePath);
        self::assertSame('PDF-DATA', file_get_contents($filePath));

        $loader->load($reloaded);
        self::assertSame(1, $session->fetchMessageCalls);
    }

    public function testLoadDerivesPlainTextFromHtmlWhenTextBodyIsMissing(): void
    {
        $message = $this->createMessage();
        $session = new FakeMailboxSession();
        $session->setRemoteMessage('INBOX', 7, new RemoteMessage(
            text: null,
            html: '<p>Nur <strong>HTML</strong> &amp; Text</p><script>bad()</script>',
            attachments: [],
        ));
        self::getContainer()->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));
        $loader = $this->loader();

        $loader->load($message);

        $this->entityManager->clear();
        $reloaded = self::getContainer()->get(MessageRepository::class)->findOneById($message->getId()->toRfc4122());
        self::assertInstanceOf(Message::class, $reloaded);
        self::assertSame('Nur HTML & Text', $reloaded->getBodyText());
        self::assertSame('Nur HTML & Text', $reloaded->getSnippet());
        self::assertStringNotContainsString('bad()', (string) $reloaded->getBodyHtml());
    }

    public function testLoadPreservesParagraphBreaksInDerivedText(): void
    {
        $message = $this->createMessage();
        $session = new FakeMailboxSession();
        $session->setRemoteMessage('INBOX', 7, new RemoteMessage(
            text: null,
            html: '<p>Erster Absatz</p><p>Zweiter Absatz</p>',
            attachments: [],
        ));
        self::getContainer()->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));
        $loader = $this->loader();

        $loader->load($message);

        $this->entityManager->clear();
        $reloaded = self::getContainer()->get(MessageRepository::class)->findOneById($message->getId()->toRfc4122());
        self::assertInstanceOf(Message::class, $reloaded);
        self::assertSame("Erster Absatz\n\nZweiter Absatz", $reloaded->getBodyText());
        self::assertSame('Erster Absatz Zweiter Absatz', $reloaded->getSnippet());
    }

    public function testLoadFailureLeavesMessageUncachedAndCreatesNoFilesOrAttachments(): void
    {
        $message = $this->createMessage();
        $filesBefore = $this->attachmentStorage->listStoredFiles();
        $session = new FakeMailboxSession();
        $session->fetchMessageFailure = new ImapOperationException('raw server secret', 'IMAP_MESSAGE_FETCH_FAILED');
        self::getContainer()->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));
        $loader = $this->loader();

        try {
            $loader->load($message);
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_MESSAGE_FETCH_FAILED', $exception->getErrorCode());
        }

        $this->entityManager->clear();
        $reloaded = self::getContainer()->get(MessageRepository::class)->findOneById($message->getId()->toRfc4122());
        self::assertInstanceOf(Message::class, $reloaded);
        self::assertNull($reloaded->getBodyFetchedAt());
        self::assertNull($reloaded->getBodyText());
        self::assertNull($reloaded->getBodyHtml());

        $attachmentRepository = self::getContainer()->get(AttachmentRepository::class);
        self::assertInstanceOf(AttachmentRepository::class, $attachmentRepository);
        self::assertSame([], $attachmentRepository->findByMessage($reloaded));
        self::assertSame($filesBefore, $this->attachmentStorage->listStoredFiles());
    }

    private function loader(): MessageContentLoader
    {
        $loader = self::getContainer()->get(MessageContentLoader::class);
        self::assertInstanceOf(MessageContentLoader::class, $loader);

        return $loader;
    }

    private function createMessage(): Message
    {
        $account = new Account(
            name: 'Work Mail',
            emailAddress: 'work@example.com',
            provider: MailProvider::Gmx,
            imapHost: 'imap.gmx.net',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmx.net',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
        $folder = new Folder($account, 'INBOX', '.', SpecialFolderRole::Inbox);
        $message = new Message($account, $folder, 7, subject: 'Testnachricht');
        $this->entityManager->persist($account);
        $this->entityManager->persist($folder);
        $this->entityManager->persist($message);
        $this->entityManager->flush();

        return $message;
    }

    private function cleanupDatabase(): void
    {
        $this->connection->executeStatement('DELETE FROM attachment');
        $this->connection->executeStatement('DELETE FROM message');
        $this->connection->executeStatement('DELETE FROM folder');
        $this->connection->executeStatement('DELETE FROM account');
    }
}
