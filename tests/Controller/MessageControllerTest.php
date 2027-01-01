<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Account;
use App\Entity\Attachment;
use App\Entity\Folder;
use App\Entity\Message;
use App\Entity\User;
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
use App\Tests\Support\FakeMailboxClient;
use App\Tests\Support\FakeMailboxSession;
use App\Tests\Support\TwoFactorTestUser;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class MessageControllerTest extends WebTestCase
{
    protected function tearDown(): void
    {
        try {
            $container = self::getContainer();
            $attachmentRepository = $container->get(AttachmentRepository::class);
            $storage = $container->get(AttachmentStorage::class);
            self::assertInstanceOf(AttachmentRepository::class, $attachmentRepository);
            self::assertInstanceOf(AttachmentStorage::class, $storage);

            foreach ($attachmentRepository->findAllStoragePaths() as $storagePath) {
                $storage->delete($storagePath);
            }

            $this->cleanupDatabase();
        } catch (\Throwable) {
            // Kernel may already be shut down; database rows are cleaned in the next test's setup.
        }

        parent::tearDown();
    }

    public function testGuestIsRedirectedFromMessageAndAttachmentToLogin(): void
    {
        $client = self::createClient();

        $client->request('GET', '/messages/01900000-0000-7000-8000-000000000000');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));

        $client->request('GET', '/attachments/01900000-0000-7000-8000-000000000000');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testDetailShowsHeadersBodiesAndAttachmentsFromCache(): void
    {
        $client = $this->createAuthenticatedClient();
        $message = $this->createMessage(
            fromAddresses: [['name' => 'Alice Absender', 'email' => 'alice@example.com']],
            toAddresses: [['name' => 'Bob Empfänger', 'email' => 'bob@example.com']],
            ccAddresses: [['name' => '', 'email' => 'cc@example.com']],
            subject: 'Quartalsbericht',
        );
        $message->setBodyContent('Plain Body', '<p>HTML Body</p>', new \DateTimeImmutable());
        $message->setFlags(false, true);
        $storage = $this->attachmentStorage();
        $storagePath = $storage->store('PDFDATA');
        $attachment = new Attachment($message, 'Bericht.pdf', 'application/pdf', 7);
        $attachment->setStoragePath($storagePath);
        $this->entityManager()->persist($attachment);
        $this->entityManager()->flush();
        $messageId = $message->getId()->toRfc4122();
        $attachmentId = $attachment->getId()->toRfc4122();

        $crawler = $client->request('GET', '/messages/'.$messageId);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Quartalsbericht');
        $content = (string) $crawler->filter('article[aria-labelledby="message-heading"]')->text();
        self::assertStringContainsString('Alice Absender', $content);
        self::assertStringContainsString('alice@example.com', $content);
        self::assertStringContainsString('bob@example.com', $content);
        self::assertStringContainsString('cc@example.com', $content);
        self::assertStringContainsString('Work Mail', $content);
        self::assertStringContainsString('Posteingang', $content);
        self::assertStringContainsString('Plain Body', $content);
        self::assertStringContainsString('HTML Body', $content);
        self::assertStringContainsString('Bericht.pdf', $content);
        self::assertStringContainsString('Markiert', $content);
        self::assertCount(1, $crawler->filter('article a[href="/attachments/'.$attachmentId.'"]'));
        self::assertCount(1, $crawler->filter('article a[href^="/folders/"]'));
    }

    public function testDetailLazyLoadsAndSanitizesViaFakeClient(): void
    {
        $client = $this->createAuthenticatedClient();
        $message = $this->createMessage(subject: 'Lazy Mail');
        $messageId = $message->getId()->toRfc4122();
        $session = new FakeMailboxSession();
        $session->setRemoteMessage('INBOX', 7, new RemoteMessage(
            text: 'Plain text content',
            html: '<p>HTML content <script>alert(1)</script><img src="https://tracker.example/pixel.png" onerror="alert(2)"><a href="https://example.com" onclick="alert(3)">Link</a></p>',
            attachments: [
                new RemoteAttachment('Datei.txt', 'text/plain', 'cid-1', false, 'hello'),
            ],
        ));
        self::getContainer()->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));

        $crawler = $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('section[aria-labelledby="inbox-heading"] a[href="/messages/'.$messageId.'"]'));

        $crawler = $client->request('GET', '/messages/'.$messageId);

        self::assertResponseIsSuccessful();
        self::assertSame(1, $session->fetchMessageCalls);
        $content = (string) $crawler->filter('article[aria-labelledby="message-heading"]')->text();
        self::assertStringContainsString('Plain text content', $content);
        self::assertStringContainsString('HTML content', $content);
        self::assertStringContainsString('Link', $content);
        self::assertStringContainsString('Datei.txt', $content);
        self::assertStringNotContainsString('alert(1)', $content);
        self::assertStringNotContainsString('tracker.example', $content);
        self::assertStringNotContainsString('onclick', $content);

        $this->entityManager()->clear();
        $reloaded = $this->messageRepository()->findOneById($messageId);
        self::assertInstanceOf(Message::class, $reloaded);
        self::assertNotNull($reloaded->getBodyFetchedAt());
        self::assertSame('Plain text content', $reloaded->getBodyText());
        self::assertStringNotContainsString('<script', (string) $reloaded->getBodyHtml());
        self::assertStringNotContainsString('tracker.example', (string) $reloaded->getBodyHtml());
        $attachments = $this->attachmentRepository()->findByMessage($reloaded);
        self::assertCount(1, $attachments);
        $storagePath = $attachments[0]->getStoragePath();
        self::assertNotNull($storagePath);
        $filePath = $this->attachmentStorage()->resolveExistingPath($storagePath);
        self::assertNotNull($filePath);
        self::assertSame('hello', file_get_contents($filePath));

        $client->request('GET', '/messages/'.$messageId);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $session->fetchMessageCalls);
    }

    public function testDetailShowsFriendlyErrorWhenImapFetchFails(): void
    {
        $client = $this->createAuthenticatedClient();
        $message = $this->createMessage(subject: 'Fehler Mail');
        $messageId = $message->getId()->toRfc4122();
        $session = new FakeMailboxSession();
        $session->fetchMessageFailure = new ImapOperationException('raw server secret', 'IMAP_MESSAGE_FETCH_FAILED');
        self::getContainer()->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));

        $crawler = $client->request('GET', '/messages/'.$messageId);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Die Nachricht konnte nicht vom Mailserver geladen werden.', (string) $crawler->filter('[role="alert"]')->text());
        self::assertStringNotContainsString('raw server secret', (string) $client->getResponse()->getContent());
        self::assertCount(1, $crawler->filter('article [role="alert"] a[href="/messages/'.$messageId.'"]'));
        $this->entityManager()->clear();
        $reloaded = $this->messageRepository()->findOneById($messageId);
        self::assertInstanceOf(Message::class, $reloaded);
        self::assertNull($reloaded->getBodyFetchedAt());
        self::assertSame([], $this->attachmentRepository()->findByMessage($reloaded));
    }

    public function testDownloadAttachmentStreamsWithSafeHeaders(): void
    {
        $client = $this->createAuthenticatedClient();
        $message = $this->createMessage();
        $storagePath = $this->attachmentStorage()->store('PDFDATA');
        $attachment = new Attachment($message, 'Bericht.pdf', 'application/pdf', 7);
        $attachment->setStoragePath($storagePath);
        $this->entityManager()->persist($attachment);
        $this->entityManager()->flush();

        $client->request('GET', '/attachments/'.$attachment->getId()->toRfc4122());

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        $cacheControl = (string) $client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertResponseHeaderSame('Content-Length', '7');
        $disposition = (string) $client->getResponse()->headers->get('Content-Disposition');
        self::assertStringStartsWith('attachment;', $disposition);
        self::assertStringContainsString('Bericht.pdf', $disposition);
        self::assertInstanceOf(StreamedResponse::class, $client->getResponse());
        self::assertSame('PDFDATA', $client->getInternalResponse()->getContent());
    }

    public function testDownloadSanitizesDangerousFilenameAndMimeType(): void
    {
        $client = $this->createAuthenticatedClient();
        $message = $this->createMessage();
        $storagePath = $this->attachmentStorage()->store('<script>alert(1)</script>');
        $attachment = new Attachment($message, "evil\r\nX-Injected: 1\".html", 'text/html');
        $attachment->setStoragePath($storagePath);
        $this->entityManager()->persist($attachment);
        $this->entityManager()->flush();

        $client->request('GET', '/attachments/'.$attachment->getId()->toRfc4122());

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/octet-stream');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertFalse($client->getResponse()->headers->has('X-Injected'));
        $disposition = (string) $client->getResponse()->headers->get('Content-Disposition');
        self::assertStringStartsWith('attachment;', $disposition);
        self::assertStringNotContainsString("\r", $disposition);
        self::assertStringNotContainsString("\n", $disposition);
    }

    public function testDownloadRejectsTraversalPathMissingFileAndUnknownAttachment(): void
    {
        $client = $this->createAuthenticatedClient();
        $message = $this->createMessage();
        $sentinel = $this->attachmentsDirectory().'/../sentinel.txt';
        file_put_contents($sentinel, 'keep');

        try {
            $traversal = new Attachment($message, 'outside.txt', 'text/plain');
            $traversal->setStoragePath('../sentinel.txt');
            $missing = new Attachment($message, 'missing.txt', 'text/plain');
            $missing->setStoragePath('does-not-exist');
            $noPath = new Attachment($message, 'nopath.txt', 'text/plain');
            $this->entityManager()->persist($traversal);
            $this->entityManager()->persist($missing);
            $this->entityManager()->persist($noPath);
            $this->entityManager()->flush();

            $client->request('GET', '/attachments/'.$traversal->getId()->toRfc4122());
            self::assertResponseStatusCodeSame(404);
            self::assertFileExists($sentinel);

            $client->request('GET', '/attachments/'.$missing->getId()->toRfc4122());
            self::assertResponseStatusCodeSame(404);

            $client->request('GET', '/attachments/'.$noPath->getId()->toRfc4122());
            self::assertResponseStatusCodeSame(404);

            $client->request('GET', '/attachments/not-a-uuid');
            self::assertResponseStatusCodeSame(404);
        } finally {
            @unlink($sentinel);
        }
    }

    public function testUnknownMessageReturnsNotFound(): void
    {
        $client = $this->createAuthenticatedClient();

        $client->request('GET', '/messages/not-a-uuid');
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/messages/01900000-0000-7000-8000-000000000000');
        self::assertResponseStatusCodeSame(404);
    }

    private function createAuthenticatedClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->cleanupDatabase();
        $entityManager = $this->entityManager();
        $user = TwoFactorTestUser::enable(new User('admin@example.com', 'unused'));
        $entityManager->persist($user);
        $entityManager->flush();
        $client->loginUser($user);

        return $client;
    }

    /**
     * @param list<array{name: string, email: string}> $fromAddresses
     * @param list<array{name: string, email: string}> $toAddresses
     * @param list<array{name: string, email: string}> $ccAddresses
     */
    private function createMessage(
        array $fromAddresses = [['name' => 'Sender', 'email' => 'sender@example.com']],
        array $toAddresses = [['name' => 'Empfänger', 'email' => 'recipient@example.com']],
        array $ccAddresses = [],
        ?string $subject = 'Testnachricht',
    ): Message {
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
        $message = new Message(
            account: $account,
            folder: $folder,
            uid: 7,
            subject: $subject,
            fromAddresses: $fromAddresses,
            toAddresses: $toAddresses,
            ccAddresses: $ccAddresses,
            date: new \DateTimeImmutable('2026-12-29 10:00:00'),
        );
        $this->entityManager()->persist($account);
        $this->entityManager()->persist($folder);
        $this->entityManager()->persist($message);
        $this->entityManager()->flush();

        return $message;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function messageRepository(): MessageRepository
    {
        $repository = self::getContainer()->get(MessageRepository::class);
        self::assertInstanceOf(MessageRepository::class, $repository);

        return $repository;
    }

    private function attachmentRepository(): AttachmentRepository
    {
        $repository = self::getContainer()->get(AttachmentRepository::class);
        self::assertInstanceOf(AttachmentRepository::class, $repository);

        return $repository;
    }

    private function attachmentStorage(): AttachmentStorage
    {
        $storage = self::getContainer()->get(AttachmentStorage::class);
        self::assertInstanceOf(AttachmentStorage::class, $storage);

        return $storage;
    }

    private function attachmentsDirectory(): string
    {
        $projectDir = self::getContainer()->getParameter('kernel.project_dir');

        return $projectDir.'/var/attachments';
    }

    private function cleanupDatabase(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $connection->executeStatement('DELETE FROM attachment');
        $connection->executeStatement('DELETE FROM message');
        $connection->executeStatement('DELETE FROM folder');
        $connection->executeStatement('DELETE FROM account');
        $connection->executeStatement('DELETE FROM app_user');
    }
}
