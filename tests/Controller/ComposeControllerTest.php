<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Account;
use App\Entity\Folder;
use App\Entity\Message;
use App\Entity\User;
use App\Enum\AuthType;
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
use App\Tests\Support\TwoFactorTestUser;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final class ComposeControllerTest extends WebTestCase
{
    private string $tempDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDirectory = sys_get_temp_dir().'/mailhub-compose-test-'.bin2hex(random_bytes(8));
        mkdir($this->tempDirectory, 0700, true);
    }

    protected function tearDown(): void
    {
        try {
            $this->removeDirectory($this->tempDirectory);
            $this->cleanupDatabase();
        } catch (\Throwable) {
            // Kernel may already be shut down; database rows are cleaned in the next test's setup.
        }

        parent::tearDown();
    }

    public function testGuestIsRedirectedFromComposeRoutesToLogin(): void
    {
        $client = self::createClient();

        foreach ([
            ['GET', '/compose'],
            ['POST', '/compose'],
            ['GET', '/messages/01900000-0000-7000-8000-000000000000/reply'],
            ['POST', '/messages/01900000-0000-7000-8000-000000000000/reply'],
            ['GET', '/messages/01900000-0000-7000-8000-000000000000/forward'],
            ['POST', '/messages/01900000-0000-7000-8000-000000000000/forward'],
        ] as [$method, $url]) {
            $client->request($method, $url);
            self::assertResponseRedirects();
            self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
        }
    }

    public function testComposeEmptyStateWhenNoAccountsExist(): void
    {
        $client = $this->createAuthenticatedClient();

        $crawler = $client->request('GET', '/compose');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Noch keine Konten', (string) $crawler->filter('main')->text());
        self::assertCount(1, $crawler->filter('main a[href="/accounts/new"]'));
        self::assertCount(0, $crawler->filter('form[name="compose"]'));
    }

    public function testComposeSendsMailWithAttachmentAndShowsSuccessFlash(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $transport = new FakeSmtpTransport();
        $session = new FakeMailboxSession();
        $this->installFakes($transport, $session);

        $crawler = $client->request('GET', '/compose');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="compose"]');
        self::assertCount(1, $form);
        self::assertCount(1, $form->filter('select[name="compose[account]"]'));
        self::assertCount(1, $form->filter('input[type="file"][multiple][name="compose[attachments][]"]'));
        self::assertCount(1, $form->filter('[data-controller="compose-attachments"]'));
        $token = $this->formToken($crawler);

        $uploadPath = $this->tempDirectory.'/notiz.txt';
        file_put_contents($uploadPath, 'Attachment marker');
        $upload = new UploadedFile($uploadPath, 'notiz.txt', 'text/plain', null, true);
        $secondUploadPath = $this->tempDirectory.'/zweite.txt';
        file_put_contents($secondUploadPath, 'Second marker');
        $secondUpload = new UploadedFile($secondUploadPath, 'zweite.txt', 'text/plain', null, true);

        $client->request('POST', '/compose', $this->composePayload($account, $token, [
            'to' => 'recipient@example.com, "Doe, John" <john@example.com>',
            'cc' => 'copy@example.com',
            'bcc' => 'hidden@example.com',
            'subject' => 'Hallo MailHub',
            'text' => 'Command body marker',
        ]), [
            'compose' => ['attachments' => [$upload, $secondUpload]],
        ]);

        self::assertResponseRedirects('/');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('E-Mail wurde gesendet.', (string) $crawler->filter('[role="status"]')->text());

        self::assertSame(1, $transport->attempts);
        $raw = $transport->sent[0]['raw'];
        self::assertStringContainsString('To: recipient@example.com, "Doe, John" <john@example.com>', str_replace("\r\n ", ' ', $raw));
        self::assertStringContainsString('Cc: copy@example.com', $raw);
        self::assertStringNotContainsString('Bcc:', $raw);
        self::assertStringContainsString('Subject: Hallo MailHub', $raw);
        self::assertStringContainsString('Command body marker', $raw);
        self::assertStringContainsString('notiz.txt', $raw);
        self::assertStringContainsString(base64_encode('Attachment marker'), $raw);
        self::assertStringContainsString('zweite.txt', $raw);
        self::assertStringContainsString(base64_encode('Second marker'), $raw);
        self::assertCount(4, $transport->sent[0]['envelope']->getRecipients());
        self::assertCount(1, $session->actionCalls);
        self::assertSame('append', $session->actionCalls[0]['action']);
        self::assertSame('Sent', $session->actionCalls[0]['path']);
        self::assertSame($raw, $session->actionCalls[0]['message']);
        self::assertSame([], $this->attachmentStorage()->listStoredFiles());

        $body = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('smtp-secret-password', $body);
        self::assertStringNotContainsString((string) $account->getEncryptedPassword(), $body);
    }

    public function testReplyPrefillsFieldsAndSendsThreadingHeaders(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $message = $this->createMessage(
            account: $account,
            folder: $inbox,
            uid: 7,
            subject: 'AW: Angebot',
            messageId: 'orig@example.com',
            fromAddresses: [['name' => 'Alice Absender', 'email' => 'alice@example.com']],
            replyToAddresses: [['name' => 'Reply Desk', 'email' => 'reply@example.com']],
            references: ['root@example.com', 'parent@example.com'],
            bodyText: "Original body line1\nline2",
        );
        $transport = new FakeSmtpTransport();
        $session = new FakeMailboxSession();
        $this->installFakes($transport, $session);

        $crawler = $client->request('GET', '/messages/'.$message->getId()->toRfc4122().'/reply');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Antworten');
        self::assertSame($account->getId()->toRfc4122(), $crawler->filter('select[name="compose[account]"] option[selected]')->attr('value'));
        self::assertStringContainsString('reply@example.com', (string) $crawler->filter('input[name="compose[to]"]')->attr('value'));
        self::assertSame('AW: Angebot', $crawler->filter('input[name="compose[subject]"]')->attr('value'));
        $text = (string) $crawler->filter('textarea[name="compose[text]"]')->text();
        self::assertStringContainsString('Am ', $text);
        self::assertStringContainsString('schrieb', $text);
        self::assertStringContainsString('> Original body line1', $text);
        self::assertStringContainsString('> line2', $text);
        self::assertCount(1, $crawler->filter('a[href="/messages/'.$message->getId()->toRfc4122().'"]'));

        $token = $this->formToken($crawler);
        $client->request('POST', '/messages/'.$message->getId()->toRfc4122().'/reply', $this->composePayload($account, $token, [
            'to' => 'reply@example.com',
            'subject' => 'AW: Angebot',
            'text' => 'Meine Antwort',
        ]));

        self::assertResponseRedirects('/');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('E-Mail wurde gesendet.', (string) $crawler->filter('[role="status"]')->text());
        $raw = $transport->sent[0]['raw'];
        self::assertStringContainsString('To: reply@example.com', $raw);
        self::assertStringContainsString('In-Reply-To: <orig@example.com>', $raw);
        self::assertStringContainsString('References:', $raw);
        self::assertStringContainsString('root@example.com', $raw);
        self::assertStringContainsString('parent@example.com', $raw);
        self::assertStringContainsString('orig@example.com', $raw);
        self::assertCount(1, $transport->sent[0]['envelope']->getRecipients());
        self::assertSame('reply@example.com', $transport->sent[0]['envelope']->getRecipients()[0]->getAddress());
        self::assertSame('Sent', $session->actionCalls[0]['path']);
    }

    public function testForwardPrefillsQuotedMessageAndSendsWithoutThreadingHeaders(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $message = $this->createMessage(
            account: $account,
            folder: $inbox,
            uid: 8,
            subject: 'AW: Angebot',
            messageId: 'orig@example.com',
            fromAddresses: [['name' => 'Alice Absender', 'email' => 'alice@example.com']],
            toAddresses: [['name' => 'Work Mail', 'email' => 'work@example.com']],
            references: ['root@example.com'],
            bodyText: 'Original body',
        );
        $transport = new FakeSmtpTransport();
        $session = new FakeMailboxSession();
        $this->installFakes($transport, $session);

        $crawler = $client->request('GET', '/messages/'.$message->getId()->toRfc4122().'/forward');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Weiterleiten');
        self::assertSame('', (string) $crawler->filter('input[name="compose[to]"]')->attr('value'));
        self::assertSame('Fwd: AW: Angebot', $crawler->filter('input[name="compose[subject]"]')->attr('value'));
        $text = (string) $crawler->filter('textarea[name="compose[text]"]')->text();
        self::assertStringContainsString('Weitergeleitete Nachricht', $text);
        self::assertStringContainsString('Von:', $text);
        self::assertStringContainsString('Original body', $text);

        $token = $this->formToken($crawler);
        $client->request('POST', '/messages/'.$message->getId()->toRfc4122().'/forward', $this->composePayload($account, $token, [
            'to' => 'ziel@example.com',
            'subject' => 'Fwd: AW: Angebot',
            'text' => "Weitergeleitet\n\nOriginal body",
        ]));

        self::assertResponseRedirects('/');
        self::assertSame(1, $transport->attempts);
        $raw = $transport->sent[0]['raw'];
        self::assertStringContainsString('To: ziel@example.com', $raw);
        self::assertStringNotContainsString("\nIn-Reply-To:", $raw);
        self::assertStringNotContainsString("\nReferences:", $raw);
        self::assertStringContainsString('Original body', $raw);
        self::assertSame('ziel@example.com', $transport->sent[0]['envelope']->getRecipients()[0]->getAddress());
        self::assertSame('Sent', $session->actionCalls[0]['path']);
    }

    public function testComposeValidationCsrfAndAttachmentErrorsPreserveDraft(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $transport = new FakeSmtpTransport();
        $session = new FakeMailboxSession();
        $this->installFakes($transport, $session);

        $crawler = $client->request('GET', '/compose');
        $token = $this->formToken($crawler);

        $client->request('POST', '/compose', $this->composePayload($account, $token, [
            'to' => '',
            'subject' => 'Entwurf Betreff',
            'text' => 'Entwurf Text',
        ]));
        self::assertResponseIsSuccessful();
        $body = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Bitte gib mindestens einen Empfänger ein.', $body);
        self::assertStringContainsString('value="Entwurf Betreff"', $body);
        self::assertStringContainsString('Entwurf Text', $body);
        self::assertSame(0, $transport->attempts);

        $client->request('POST', '/compose', $this->composePayload($account, 'invalid-token'));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Der CSRF-Token ist ungültig.', (string) $client->getResponse()->getContent());
        self::assertSame(0, $transport->attempts);

        $client->request('POST', '/compose', $this->composePayload($account, $token, [
            'to' => 'not-an-email',
        ]));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Mindestens eine E-Mail-Adresse ist ungültig.', (string) $client->getResponse()->getContent());
        self::assertSame(0, $transport->attempts);

        $uploadPath = $this->tempDirectory.'/page.html';
        file_put_contents($uploadPath, '<html><body>bad</body></html>');
        $upload = new UploadedFile($uploadPath, 'page.html', 'text/html', null, true);
        $client->request('POST', '/compose', $this->composePayload($account, $token), [
            'compose' => ['attachments' => [$upload]],
        ]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Mindestens ein Anhangstyp ist nicht erlaubt.', (string) $client->getResponse()->getContent());
        self::assertSame(0, $transport->attempts);
        self::assertSame([], $this->attachmentStorage()->listStoredFiles());

        $invalidUploadPath = $this->tempDirectory.'/zu-gross.txt';
        file_put_contents($invalidUploadPath, 'content');
        $invalidUpload = new UploadedFile($invalidUploadPath, 'zu-gross.txt', 'text/plain', \UPLOAD_ERR_INI_SIZE, true);
        $client->request('POST', '/compose', $this->composePayload($account, $token), [
            'compose' => ['attachments' => [$invalidUpload]],
        ]);
        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('/zu groß|hochgeladen werden/', (string) $client->getResponse()->getContent());
        self::assertSame(0, $transport->attempts);
    }

    public function testReplyRequiresCsrfAndUnknownMessageOrAccountReturnsNotFound(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $message = $this->createMessage($account, $inbox, 12, 'CSRF', 'csrf@example.com', bodyText: 'Body');
        $transport = new FakeSmtpTransport();
        $this->installFakes($transport, new FakeMailboxSession());

        $client->request('POST', '/messages/'.$message->getId()->toRfc4122().'/reply', $this->composePayload($account, 'invalid-token'));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Der CSRF-Token ist ungültig.', (string) $client->getResponse()->getContent());
        self::assertSame(0, $transport->attempts);

        $client->request('GET', '/messages/01900000-0000-7000-8000-000000000000/reply');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/messages/01900000-0000-7000-8000-000000000000/forward');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/compose?account=not-a-uuid');
        self::assertResponseStatusCodeSame(404);
    }

    public function testSmtpFailureShowsFriendlyErrorWithoutLeakingDetails(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $transport = new FakeSmtpTransport();
        $transport->failure = new TransportException('535 raw secret smtp-secret-password body-marker');
        $session = new FakeMailboxSession();
        $this->installFakes($transport, $session);
        $token = $this->tokenFromPage($client, '/compose');

        $client->request('POST', '/compose', $this->composePayload($account, $token, [
            'subject' => 'Failure',
            'text' => 'body-marker',
        ]));

        self::assertResponseIsSuccessful();
        $response = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Die E-Mail konnte nicht über den Mailserver versendet werden. Bitte Server und Zugangsdaten prüfen.', $response);
        self::assertStringNotContainsString('raw secret', $response);
        self::assertStringNotContainsString('smtp-secret-password', $response);
        self::assertSame(1, $transport->attempts);
        self::assertSame([], $session->actionCalls);
    }

    public function testAppendFailureShowsSuccessAndWarningWithoutResending(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $transport = new FakeSmtpTransport();
        $session = new FakeMailboxSession();
        $session->actionFailure = new ImapOperationException('append failed', 'IMAP_APPEND_FAILED');
        $session->failAction = 'append';
        $this->installFakes($transport, $session);
        $token = $this->tokenFromPage($client, '/compose');

        $client->request('POST', '/compose', $this->composePayload($account, $token));

        self::assertResponseRedirects('/');
        $client->followRedirect();
        $body = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('E-Mail wurde gesendet.', $body);
        self::assertStringContainsString(
            'E-Mail wurde gesendet, konnte aber nicht im Gesendet-Ordner gespeichert werden: Die Kopie wurde vom Mailserver nicht angenommen.',
            $body,
        );
        self::assertSame(1, substr_count($body, 'konnte aber nicht im Gesendet-Ordner gespeichert werden'));
        self::assertSame(1, $transport->attempts);
        self::assertCount(1, $session->actionCalls);
    }

    public function testRateLimitIsMappedToFriendlyFormError(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $transport = new FakeSmtpTransport();
        $session = new FakeMailboxSession();
        $this->installFakes($transport, $session);
        $limiter = self::getContainer()->get('limiter.mail_send');
        self::assertInstanceOf(RateLimiterFactory::class, $limiter);
        $limiter->create('mail-send:'.$account->getId()->toRfc4122())->consume(10);
        $token = $this->tokenFromPage($client, '/compose');

        $client->request('POST', '/compose', $this->composePayload($account, $token));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Zu viele E-Mails für dieses Konto in kurzer Zeit. Bitte versuche es später erneut.',
            (string) $client->getResponse()->getContent(),
        );
        self::assertSame(0, $transport->attempts);
        self::assertSame([], $session->actionCalls);
    }

    public function testReplyFallbackFromAddressAndHtmlOnlyQuotePreserveStructure(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $message = $this->createMessage(
            account: $account,
            folder: $inbox,
            uid: 10,
            subject: 'Angebot ohne Präfix',
            messageId: 'html@example.com',
            fromAddresses: [['name' => 'Alice Absender', 'email' => 'alice@example.com']],
            bodyHtml: '<p>Erster Absatz</p><p>Zweiter Absatz</p>',
        );
        $alreadyPrefixed = $this->createMessage($account, $inbox, 13, 'Fwd: Angebot', 'fwd@example.com', bodyText: 'Body');

        $crawler = $client->request('GET', '/messages/'.$message->getId()->toRfc4122().'/reply');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('alice@example.com', (string) $crawler->filter('input[name="compose[to]"]')->attr('value'));
        self::assertSame('Re: Angebot ohne Präfix', $crawler->filter('input[name="compose[subject]"]')->attr('value'));
        $textNode = $crawler->filter('textarea[name="compose[text]"]')->getNode(0);
        self::assertInstanceOf(\DOMElement::class, $textNode);
        $text = $textNode->textContent;
        self::assertStringContainsString('> Erster Absatz', $text);
        self::assertStringContainsString('> Zweiter Absatz', $text);
        self::assertStringNotContainsString('> Erster Absatz > Zweiter Absatz', $text);

        $crawler = $client->request('GET', '/messages/'.$message->getId()->toRfc4122().'/forward');
        self::assertSame('Fwd: Angebot ohne Präfix', $crawler->filter('input[name="compose[subject]"]')->attr('value'));

        $crawler = $client->request('GET', '/messages/'.$alreadyPrefixed->getId()->toRfc4122().'/forward');
        self::assertSame('Fwd: Angebot', $crawler->filter('input[name="compose[subject]"]')->attr('value'));
    }

    public function testReplyShowsWarningWhenOriginalBodyCannotBeLoaded(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $message = $this->createMessage($account, $inbox, 11, 'Ohne Body', 'body@example.com');
        $session = new FakeMailboxSession();
        $session->fetchMessageFailure = new ImapOperationException('raw failure', 'IMAP_MESSAGE_FETCH_FAILED');
        $this->installFakes(new FakeSmtpTransport(), $session);

        $crawler = $client->request('GET', '/messages/'.$message->getId()->toRfc4122().'/reply');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Der Originaltext konnte nicht geladen werden', (string) $crawler->filter('[role="status"]')->text());
        self::assertStringContainsString('Antworten', (string) $crawler->filter('main h1')->text());
    }

    public function testDetailShowsReplyAndForwardLinks(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $message = $this->createMessage($account, $inbox, 9, 'Detail Mail', 'detail@example.com', bodyText: 'Body');

        $crawler = $client->request('GET', '/messages/'.$message->getId()->toRfc4122());

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('article a[href="/messages/'.$message->getId()->toRfc4122().'/reply"]'));
        self::assertCount(1, $crawler->filter('article a[href="/messages/'.$message->getId()->toRfc4122().'/forward"]'));
        self::assertStringContainsString('Antworten', (string) $crawler->filter('article a[href="/messages/'.$message->getId()->toRfc4122().'/reply"]')->text());
        self::assertStringContainsString('Weiterleiten', (string) $crawler->filter('article a[href="/messages/'.$message->getId()->toRfc4122().'/forward"]')->text());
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

    private function installFakes(FakeSmtpTransport $transport, FakeMailboxSession $session): FakeSmtpTransportFactory
    {
        $factory = new FakeSmtpTransportFactory($transport);
        $container = self::getContainer();
        $container->set(SmtpTransportFactory::class, $factory);
        $container->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));

        return $factory;
    }

    private function createAccount(string $emailAddress = 'work@example.com'): Account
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
        $account->setEncryptedPassword($this->encryption()->encrypt('smtp-secret-password'));
        $this->entityManager()->persist($account);
        $this->entityManager()->persist(new Folder($account, 'Sent', '/', SpecialFolderRole::Sent));
        $this->entityManager()->flush();

        return $account;
    }

    private function createFolder(Account $account, string $name, SpecialFolderRole $role): Folder
    {
        $folder = new Folder($account, $name, '/', $role);
        $this->entityManager()->persist($folder);
        $this->entityManager()->flush();

        return $folder;
    }

    /**
     * @param list<array{name: string, email: string}> $fromAddresses
     * @param list<array{name: string, email: string}> $toAddresses
     * @param list<array{name: string, email: string}> $replyToAddresses
     * @param list<string>                             $references
     */
    private function createMessage(
        Account $account,
        Folder $folder,
        int $uid,
        ?string $subject,
        ?string $messageId = null,
        array $fromAddresses = [['name' => 'Alice', 'email' => 'alice@example.com']],
        array $toAddresses = [['name' => 'Work Mail', 'email' => 'work@example.com']],
        array $replyToAddresses = [],
        array $references = [],
        ?string $bodyText = null,
        ?string $bodyHtml = null,
    ): Message {
        $message = new Message(
            account: $account,
            folder: $folder,
            uid: $uid,
            messageId: $messageId,
            subject: $subject,
            fromAddresses: $fromAddresses,
            toAddresses: $toAddresses,
            replyToAddresses: $replyToAddresses,
            references: $references,
            date: new \DateTimeImmutable('2026-12-29 10:00:00'),
        );

        if (null !== $bodyText || null !== $bodyHtml) {
            $message->setBodyContent($bodyText, $bodyHtml, new \DateTimeImmutable('2026-12-29 10:05:00'));
        }

        $this->entityManager()->persist($message);
        $this->entityManager()->flush();

        return $message;
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, array<string, string>>
     */
    private function composePayload(Account $account, string $token, array $overrides = []): array
    {
        return [
            'compose' => array_merge([
                'account' => $account->getId()->toRfc4122(),
                'to' => 'recipient@example.com',
                'cc' => '',
                'bcc' => '',
                'subject' => 'Betreff',
                'text' => 'Text',
                '_token' => $token,
            ], $overrides),
        ];
    }

    private function tokenFromPage(KernelBrowser $client, string $url): string
    {
        $crawler = $client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $this->formToken($crawler);
    }

    private function formToken(\Symfony\Component\DomCrawler\Crawler $crawler): string
    {
        $token = $crawler->filter('form[name="compose"] input[name="compose[_token]"]')->attr('value');
        self::assertIsString($token);

        return $token;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function encryption(): EncryptionService
    {
        $encryption = self::getContainer()->get(EncryptionService::class);
        self::assertInstanceOf(EncryptionService::class, $encryption);

        return $encryption;
    }

    private function attachmentStorage(): OutgoingAttachmentStorage
    {
        $storage = self::getContainer()->get(OutgoingAttachmentStorage::class);
        self::assertInstanceOf(OutgoingAttachmentStorage::class, $storage);

        return $storage;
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
        $rateLimiterPool = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterPool);
        $rateLimiterPool->clear();

        foreach ($this->attachmentStorage()->listStoredFiles() as $storagePath) {
            $this->attachmentStorage()->delete($storagePath);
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
