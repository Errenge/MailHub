<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Account;
use App\Entity\Attachment;
use App\Entity\Folder;
use App\Entity\Message;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Enum\SpecialFolderRole;
use App\Enum\TlsMode;
use App\Repository\AccountRepository;
use App\Service\Crypto\EncryptionService;
use App\Service\Imap\Exception\ImapConnectionException;
use App\Service\Imap\ImapEngineMailboxClient;
use App\Service\Imap\MailboxClientInterface;
use App\Service\Imap\MailboxSessionInterface;
use App\Service\Imap\RemoteFolder;
use App\Service\OAuth\OAuthProviderConfigProvider;
use App\Tests\Support\FakeMailboxClient;
use App\Tests\Support\TwoFactorTestUser;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AccountControllerTest extends WebTestCase
{
    public function testGuestIsRedirectedFromAccountsToLogin(): void
    {
        $client = self::createClient();

        $client->request('GET', '/accounts');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));

        $client->request('GET', '/accounts/new');
        self::assertResponseRedirects();

        $client->request('POST', '/accounts/01900000-0000-7000-8000-000000000000/delete', ['_csrf_token' => 'irrelevant']);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testAccountListShowsStatusSyncErrorFoldersAndNeverSecrets(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount(status: AccountStatus::Error, lastSyncError: 'IMAP_AUTHENTICATION_FAILED');
        $account->setLastSyncedAt(new \DateTimeImmutable('2026-12-28 10:15:00'));
        $this->entityManager()->flush();

        $inbox = new Folder($account, 'INBOX', '.', SpecialFolderRole::Inbox);
        $work = new Folder($account, 'INBOX.Arbeit', '.', SpecialFolderRole::Other);
        $hidden = new Folder($account, 'Versteckt', '.', SpecialFolderRole::Other);
        $hidden->setActive(false);
        $this->entityManager()->persist($inbox);
        $this->entityManager()->persist($work);
        $this->entityManager()->persist($hidden);
        $this->createMessage($account, $inbox, 1, false);
        $this->createMessage($account, $inbox, 2, false);
        $this->createMessage($account, $inbox, 3, true);
        $this->createMessage($account, $work, 4, false);
        $this->entityManager()->flush();

        $crawler = $client->request('GET', '/accounts');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Konten');
        self::assertStringContainsString('Work Mail', (string) $crawler->filter('main')->text());
        self::assertStringContainsString('work@example.com', (string) $crawler->filter('main')->text());
        self::assertStringContainsString('Fehler', (string) $crawler->filter('main')->text());
        self::assertStringContainsString('Die Anmeldung am Mailserver ist fehlgeschlagen', (string) $crawler->filter('[role="alert"]')->text());
        self::assertStringContainsString('28.12.2026 10:15', (string) $crawler->filter('main')->text());

        $foldersText = (string) $crawler->filter('section[aria-labelledby$="-folders-title"]')->text();
        self::assertStringContainsString('Posteingang', $foldersText);
        self::assertStringContainsString('Arbeit', $foldersText);
        self::assertStringContainsString('2', $foldersText);
        self::assertStringNotContainsString('Versteckt', $foldersText);
        self::assertCount(1, $crawler->filter('a[href="/folders/'.$inbox->getId()->toRfc4122().'"]'));
        self::assertCount(1, $crawler->filter('a[href="/folders/'.$work->getId()->toRfc4122().'"]'));

        $body = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('super-secret-password', $body);
        self::assertStringNotContainsString((string) $account->getEncryptedPassword(), $body);
        self::assertStringContainsString('Verbindung testen', $body);
        self::assertStringContainsString('Sync jetzt', $body);
        self::assertStringContainsString('Entfernen', $body);
    }

    public function testAccountListShowsEmptyState(): void
    {
        $client = $this->createAuthenticatedClient();

        $client->request('GET', '/accounts');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'Noch keine Konten');
        self::assertSelectorExists('main a[href="/accounts/new"]');
    }

    public function testCreateGmxAccountEncryptsPasswordAndNeverEchoesIt(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/accounts/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('main form input[type="password"]');
        self::assertSame('', (string) $crawler->filter('main form input[type="password"]')->attr('value'));
        self::assertStringContainsString('Wird verschlüsselt gespeichert und nie angezeigt.', (string) $crawler->filter('main')->text());
        self::assertStringContainsString('hotmail.it', (string) $crawler->filter('form[data-controller="provider-preset"]')->attr('data-outlook-consumer-domains'));
        self::assertCount(4, $crawler->filter('p[data-provider-hint]'));
        self::assertStringNotContainsString('hidden', (string) $crawler->filter('p[data-provider-hint="gmx"]')->attr('class'));
        self::assertStringContainsString('hidden', (string) $crawler->filter('p[data-provider-hint="gmail"]')->attr('class'));
        self::assertStringContainsString('mail.gmx.net', (string) $crawler->filter('p[data-provider-hint="gmx"]')->text());
        self::assertStringContainsString('App-Passwort', (string) $crawler->filter('p[data-provider-hint="gmx"]')->text());
        self::assertStringNotContainsString('account.form.', (string) $client->getResponse()->getContent());
        $token = $this->formToken($crawler);

        $client->request('POST', '/accounts/new', [
            'account_form' => [
                'name' => 'GMX Mail',
                'emailAddress' => 'user@gmx.de',
                'authType' => 'password',
                'provider' => 'gmx',
                'imapHost' => 'imap.gmx.net',
                'imapPort' => '993',
                'imapTlsMode' => 'implicit',
                'smtpHost' => 'mail.gmx.net',
                'smtpPort' => '587',
                'smtpTlsMode' => 'starttls',
                'password' => 'super-secret-password',
                '_token' => $token,
            ],
        ]);

        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Konto „GMX Mail“ wurde angelegt.', (string) $crawler->filter('[role="status"]')->text());

        $accounts = $this->entityManager()->getRepository(Account::class);
        self::assertInstanceOf(AccountRepository::class, $accounts);
        $account = $accounts->findOneBy(['emailAddress' => 'user@gmx.de']);
        self::assertNotNull($account);
        self::assertSame('GMX Mail', $account->getName());
        self::assertSame(MailProvider::Gmx, $account->getProvider());
        self::assertSame('imap.gmx.net', $account->getImapHost());
        self::assertSame(993, $account->getImapPort());
        self::assertSame(TlsMode::Implicit, $account->getImapTlsMode());
        self::assertSame('mail.gmx.net', $account->getSmtpHost());
        self::assertSame(587, $account->getSmtpPort());
        self::assertSame(TlsMode::Starttls, $account->getSmtpTlsMode());
        $encrypted = $account->getEncryptedPassword();
        self::assertNotNull($encrypted);
        self::assertNotSame('super-secret-password', $encrypted);
        self::assertSame('super-secret-password', $this->encryption()->decrypt($encrypted));

        $body = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('super-secret-password', $body);
        self::assertStringNotContainsString($encrypted, $body);
    }

    public function testCreateCustomAccountStoresConnectionSettings(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/accounts/new');
        $token = $this->formToken($crawler);

        $client->request('POST', '/accounts/new', [
            'account_form' => [
                'name' => 'Custom Mail',
                'emailAddress' => 'user@example.com',
                'authType' => 'password',
                'provider' => 'custom',
                'imapHost' => 'imap.example.com',
                'imapPort' => '1993',
                'imapTlsMode' => 'starttls',
                'smtpHost' => 'smtp.example.com',
                'smtpPort' => '1587',
                'smtpTlsMode' => 'implicit',
                'password' => 'custom-secret',
                '_token' => $token,
            ],
        ]);

        self::assertResponseRedirects('/accounts');
        $account = $this->entityManager()->getRepository(Account::class)->findOneBy(['emailAddress' => 'user@example.com']);
        self::assertNotNull($account);
        self::assertSame(MailProvider::Custom, $account->getProvider());
        self::assertSame('imap.example.com', $account->getImapHost());
        self::assertSame(1993, $account->getImapPort());
        self::assertSame(TlsMode::Starttls, $account->getImapTlsMode());
        self::assertSame('smtp.example.com', $account->getSmtpHost());
        self::assertSame(1587, $account->getSmtpPort());
        self::assertSame(TlsMode::Implicit, $account->getSmtpTlsMode());
    }

    public function testCreateAccountValidationErrorsAreGermanAndDoNotPersist(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/accounts/new');
        $token = $this->formToken($crawler);

        $crawler = $client->request('POST', '/accounts/new', [
            'account_form' => [
                'name' => '',
                'emailAddress' => 'not-an-email',
                'authType' => 'password',
                'provider' => 'gmx',
                'imapHost' => '',
                'imapPort' => '70000',
                'imapTlsMode' => 'implicit',
                'smtpHost' => 'smtp.gmx.net',
                'smtpPort' => '587',
                'smtpTlsMode' => 'starttls',
                'password' => '',
                '_token' => $token,
            ],
        ]);

        self::assertResponseStatusCodeSame(422);
        $text = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Bitte gib einen Anzeigenamen ein.', $text);
        self::assertStringContainsString('Bitte gib eine gültige E-Mail-Adresse ein.', $text);
        self::assertStringContainsString('Bitte gib den IMAP-Server ein.', $text);
        self::assertStringContainsString('Der Port muss zwischen 1 und 65535 liegen.', $text);
        self::assertStringContainsString('Bitte gib das Passwort ein.', $text);
        $nameInput = $crawler->filter('input[name="account_form[name]"]');
        self::assertSame('true', $nameInput->attr('aria-invalid'));
        self::assertStringContainsString('account_form_name_error1', (string) $nameInput->attr('aria-describedby'));
        self::assertCount(1, $crawler->filter('#account_form_name_error1'));
        self::assertCount(0, $this->entityManager()->getRepository(Account::class)->findAll());
    }

    public function testCreateAccountRejectsInvalidCsrfToken(): void
    {
        $client = $this->createAuthenticatedClient();

        $client->request('POST', '/accounts/new', [
            'account_form' => [
                'name' => 'CSRF Mail',
                'emailAddress' => 'csrf@example.com',
                'authType' => 'password',
                'provider' => 'gmx',
                'imapHost' => 'imap.gmx.net',
                'imapPort' => '993',
                'imapTlsMode' => 'implicit',
                'smtpHost' => 'smtp.gmx.net',
                'smtpPort' => '587',
                'smtpTlsMode' => 'starttls',
                'password' => 'secret',
                '_token' => 'invalid-token',
            ],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Der CSRF-Token ist ungültig.', (string) $client->getResponse()->getContent());
        self::assertCount(0, $this->entityManager()->getRepository(Account::class)->findAll());
    }

    public function testEditAccountKeepsCredentialsByDefaultAndCanChangePassword(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount(password: 'old-secret');
        $id = $account->getId()->toRfc4122();

        $crawler = $client->request('GET', '/accounts/'.$id.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSame('', (string) $crawler->filter('input[name="account_form[password]"]')->attr('value'));
        self::assertNotNull($crawler->filter('input[name="account_form[keepCredentials]"]')->attr('checked'));
        $token = $this->formToken($crawler);

        $client->request('POST', '/accounts/'.$id.'/edit', [
            'account_form' => [
                'name' => 'Renamed Mail',
                'emailAddress' => 'work@example.com',
                'authType' => 'password',
                'provider' => 'gmx',
                'imapHost' => 'imap.gmx.net',
                'imapPort' => '993',
                'imapTlsMode' => 'implicit',
                'smtpHost' => 'smtp.gmx.net',
                'smtpPort' => '587',
                'smtpTlsMode' => 'starttls',
                'keepCredentials' => '1',
                'password' => '',
                '_token' => $token,
            ],
        ]);
        self::assertResponseRedirects('/accounts');

        $this->entityManager()->clear();
        $reloaded = $this->accountRepository()->findOneById($id);
        self::assertNotNull($reloaded);
        self::assertSame('Renamed Mail', $reloaded->getName());
        self::assertSame('old-secret', $this->encryption()->decrypt((string) $reloaded->getEncryptedPassword()));

        $crawler = $client->request('GET', '/accounts/'.$id.'/edit');
        $token = $this->formToken($crawler);
        $client->request('POST', '/accounts/'.$id.'/edit', [
            'account_form' => [
                'name' => 'Renamed Mail',
                'emailAddress' => 'work@example.com',
                'authType' => 'password',
                'provider' => 'gmx',
                'imapHost' => 'imap.gmx.net',
                'imapPort' => '993',
                'imapTlsMode' => 'implicit',
                'smtpHost' => 'smtp.gmx.net',
                'smtpPort' => '587',
                'smtpTlsMode' => 'starttls',
                'password' => 'new-secret',
                '_token' => $token,
            ],
        ]);
        self::assertResponseRedirects('/accounts');

        $this->entityManager()->clear();
        $reloaded = $this->accountRepository()->findOneById($id);
        self::assertNotNull($reloaded);
        self::assertSame('new-secret', $this->encryption()->decrypt((string) $reloaded->getEncryptedPassword()));
    }

    public function testEditRequiresPasswordWhenCredentialsAreToBeChanged(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount(password: 'old-secret');
        $id = $account->getId()->toRfc4122();
        $crawler = $client->request('GET', '/accounts/'.$id.'/edit');
        $token = $this->formToken($crawler);

        $client->request('POST', '/accounts/'.$id.'/edit', [
            'account_form' => [
                'name' => 'Work Mail',
                'emailAddress' => 'work@example.com',
                'authType' => 'password',
                'provider' => 'gmx',
                'imapHost' => 'imap.gmx.net',
                'imapPort' => '993',
                'imapTlsMode' => 'implicit',
                'smtpHost' => 'smtp.gmx.net',
                'smtpPort' => '587',
                'smtpTlsMode' => 'starttls',
                'password' => '',
                '_token' => $token,
            ],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Bitte gib das Passwort ein.', (string) $client->getResponse()->getContent());
    }

    public function testEditRejectsNewPasswordWhenKeepCredentialsIsChecked(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount(password: 'old-secret');
        $id = $account->getId()->toRfc4122();
        $crawler = $client->request('GET', '/accounts/'.$id.'/edit');
        $token = $this->formToken($crawler);

        $client->request('POST', '/accounts/'.$id.'/edit', [
            'account_form' => [
                'name' => 'Work Mail',
                'emailAddress' => 'work@example.com',
                'authType' => 'password',
                'provider' => 'gmx',
                'imapHost' => 'imap.gmx.net',
                'imapPort' => '993',
                'imapTlsMode' => 'implicit',
                'smtpHost' => 'smtp.gmx.net',
                'smtpPort' => '587',
                'smtpTlsMode' => 'starttls',
                'keepCredentials' => '1',
                'password' => 'new-secret',
                '_token' => $token,
            ],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Entferne das Häkchen „Zugangsdaten unverändert lassen“, um das Passwort zu ändern.', (string) $client->getResponse()->getContent());
        $this->entityManager()->clear();
        $reloaded = $this->accountRepository()->findOneById($id);
        self::assertNotNull($reloaded);
        self::assertSame('old-secret', $this->encryption()->decrypt((string) $reloaded->getEncryptedPassword()));
    }

    public function testEditRejectsInvalidEmailWithoutServerError(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $id = $account->getId()->toRfc4122();
        $crawler = $client->request('GET', '/accounts/'.$id.'/edit');
        $token = $this->formToken($crawler);

        $client->request('POST', '/accounts/'.$id.'/edit', [
            'account_form' => [
                'name' => 'Work Mail',
                'emailAddress' => 'a..b@example.com',
                'authType' => 'password',
                'provider' => 'gmx',
                'imapHost' => 'imap.gmx.net',
                'imapPort' => '993',
                'imapTlsMode' => 'implicit',
                'smtpHost' => 'smtp.gmx.net',
                'smtpPort' => '587',
                'smtpTlsMode' => 'starttls',
                'keepCredentials' => '1',
                'password' => '',
                '_token' => $token,
            ],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Bitte gib eine gültige E-Mail-Adresse ein.', (string) $client->getResponse()->getContent());
    }

    public function testTestConnectionRequiresPostAndCsrf(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $id = $account->getId()->toRfc4122();

        $client->request('GET', '/accounts/'.$id.'/test');
        self::assertResponseStatusCodeSame(405);

        $client->request('POST', '/accounts/'.$id.'/test');
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', '/accounts/'.$id.'/test', ['_csrf_token' => 'invalid-token']);
        self::assertResponseStatusCodeSame(403);
        $this->entityManager()->clear();
        self::assertSame(AccountStatus::Disconnected, $this->accountRepository()->findOneById($id)?->getStatus());
    }

    public function testTestConnectionSuccessUpdatesStatusAndShowsFlash(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $id = $account->getId()->toRfc4122();
        $fake = new FakeMailboxClient([
            new RemoteFolder('INBOX', 'INBOX', '.', ['\Inbox']),
            new RemoteFolder('Sent', 'Sent', '.', ['\Sent']),
        ]);
        self::getContainer()->set(ImapEngineMailboxClient::class, $fake);

        $token = $this->accountToken($client, $id, 'test');
        $client->request('POST', '/accounts/'.$id.'/test', ['_csrf_token' => $token]);

        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Verbindung zu „Work Mail“ war erfolgreich (2 Ordner gefunden).', (string) $crawler->filter('[role="status"]')->text());
        $this->entityManager()->clear();
        $reloaded = $this->accountRepository()->findOneById($id);
        self::assertNotNull($reloaded);
        self::assertSame(AccountStatus::Connected, $reloaded->getStatus());
        self::assertNull($reloaded->getLastSyncError());
    }

    public function testTestConnectionFailureShowsFriendlyErrorWithoutSecrets(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount(password: 'super-secret-password');
        $id = $account->getId()->toRfc4122();
        $fake = new FakeMailboxClient(exception: new ImapConnectionException('raw server response with secret'));
        self::getContainer()->set(ImapEngineMailboxClient::class, $fake);

        $token = $this->accountToken($client, $id, 'test');
        $client->request('POST', '/accounts/'.$id.'/test', ['_csrf_token' => $token]);

        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        $alerts = (string) $crawler->filter('[role="alert"]')->text();
        self::assertStringContainsString('Der Mailserver ist nicht erreichbar.', $alerts);
        self::assertStringNotContainsString('raw server response', $alerts);
        $body = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('super-secret-password', $body);
        self::assertStringNotContainsString((string) $account->getEncryptedPassword(), $body);
        $this->entityManager()->clear();
        $reloaded = $this->accountRepository()->findOneById($id);
        self::assertNotNull($reloaded);
        self::assertSame(AccountStatus::Error, $reloaded->getStatus());
        self::assertSame('IMAP_CONNECTION_FAILED', $reloaded->getLastSyncError());
    }

    public function testTestConnectionIsRateLimited(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $id = $account->getId()->toRfc4122();
        $fake = new class implements MailboxClientInterface {
            public int $calls = 0;

            public function listFolders(Account $account): array
            {
                ++$this->calls;

                return [];
            }

            public function openSession(Account $account): MailboxSessionInterface
            {
                throw new \LogicException('Not used in this test.');
            }
        };
        self::getContainer()->set(ImapEngineMailboxClient::class, $fake);
        $token = $this->accountToken($client, $id, 'test');

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $client->request('POST', '/accounts/'.$id.'/test', ['_csrf_token' => $token]);
            self::assertResponseRedirects('/accounts');
        }

        $client->request('POST', '/accounts/'.$id.'/test', ['_csrf_token' => $token]);
        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Zu viele Anfragen.', (string) $crawler->filter('[role="alert"]')->text());
        self::assertSame(5, $fake->calls);
    }

    public function testSyncNowRequiresCsrfAndDispatchesMessage(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount(password: 'super-secret-password');
        $id = $account->getId()->toRfc4122();

        $client->request('GET', '/accounts/'.$id.'/sync');
        self::assertResponseStatusCodeSame(405);

        $client->request('POST', '/accounts/'.$id.'/sync', ['_csrf_token' => 'invalid-token']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->messengerQueueCount());

        $token = $this->accountToken($client, $id, 'sync');
        $client->request('POST', '/accounts/'.$id.'/sync', ['_csrf_token' => $token]);

        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Synchronisierung für „Work Mail“ wurde gestartet.', (string) $crawler->filter('[role="status"]')->text());
        self::assertSame(1, $this->messengerQueueCount());
        $body = $this->connection()->fetchOne('SELECT body FROM messenger_messages');
        self::assertIsString($body);
        self::assertStringContainsString('SyncAccountMessage', $body);
        self::assertStringContainsString($id, $body);
        self::assertStringNotContainsString('super-secret-password', $body);
    }

    public function testDeleteAccountRequiresCsrfAndRemovesLocalDataAndAttachmentFiles(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount(password: 'delete-secret');
        $id = $account->getId()->toRfc4122();
        $folder = new Folder($account, 'INBOX', '.', SpecialFolderRole::Inbox);
        $this->entityManager()->persist($folder);
        $message = $this->createMessage($account, $folder, 1, false);
        $attachment = new Attachment($message, 'file.bin', 'application/octet-stream');
        $attachment->setStoragePath('nested/file.bin');
        $this->entityManager()->persist($attachment);
        $this->entityManager()->flush();

        $attachmentsDirectory = $this->attachmentsDirectory().'/nested';
        if (!is_dir($attachmentsDirectory)) {
            mkdir($attachmentsDirectory, 0777, true);
        }
        $attachmentFile = $attachmentsDirectory.'/file.bin';
        file_put_contents($attachmentFile, 'dummy');

        $client->request('GET', '/accounts/'.$id.'/delete');
        self::assertResponseStatusCodeSame(405);

        $client->request('POST', '/accounts/'.$id.'/delete', ['_csrf_token' => 'invalid-token']);
        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->accountRepository()->findOneById($id));

        $token = $this->accountToken($client, $id, 'delete');
        $client->request('POST', '/accounts/'.$id.'/delete', ['_csrf_token' => $token]);

        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Konto „Work Mail“ wurde entfernt.', (string) $crawler->filter('[role="status"]')->text());
        $this->entityManager()->clear();
        self::assertNull($this->accountRepository()->findOneById($id));
        self::assertCount(0, $this->connection()->fetchAllAssociative('SELECT id FROM folder WHERE account_id = :id', ['id' => $id]));
        self::assertCount(0, $this->connection()->fetchAllAssociative('SELECT id FROM message WHERE account_id = :id', ['id' => $id]));
        self::assertCount(0, $this->connection()->fetchAllAssociative('SELECT id FROM attachment'));
        self::assertFileDoesNotExist($attachmentFile);
    }

    public function testDeleteDoesNotRemoveFilesOutsideAttachmentsDirectory(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $id = $account->getId()->toRfc4122();
        $folder = new Folder($account, 'INBOX', '.', SpecialFolderRole::Inbox);
        $this->entityManager()->persist($folder);
        $message = $this->createMessage($account, $folder, 1, false);
        $attachment = new Attachment($message, 'outside.txt', 'text/plain');
        $attachment->setStoragePath('../sentinel.txt');
        $this->entityManager()->persist($attachment);
        $this->entityManager()->flush();

        $sentinel = $this->attachmentsDirectory().'/../sentinel.txt';
        file_put_contents($sentinel, 'keep');

        try {
            $token = $this->accountToken($client, $id, 'delete');
            $client->request('POST', '/accounts/'.$id.'/delete', ['_csrf_token' => $token]);
            self::assertResponseRedirects('/accounts');
            self::assertFileExists($sentinel);
        } finally {
            @unlink($sentinel);
        }
    }

    public function testCreateOAuth2AccountWithoutPasswordShowsConnectButton(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/accounts/new');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('select[name="account_form[authType]"]'));
        self::assertNull($crawler->filter('input[name="account_form[password]"]')->attr('required'));
        $token = $this->formToken($crawler);

        $crawler = $client->request('POST', '/accounts/new', [
            'account_form' => [
                'name' => 'Gmail OAuth',
                'emailAddress' => 'user@gmail.com',
                'authType' => 'oauth2',
                'provider' => 'gmail',
                'imapHost' => 'imap.gmail.com',
                'imapPort' => '993',
                'imapTlsMode' => 'implicit',
                'smtpHost' => 'smtp.gmail.com',
                'smtpPort' => '587',
                'smtpTlsMode' => 'starttls',
                'password' => '',
                '_token' => $token,
            ],
        ]);

        self::assertResponseRedirects('/accounts');
        $account = $this->accountRepository()->findOneBy(['emailAddress' => 'user@gmail.com']);
        self::assertNotNull($account);
        self::assertSame(AuthType::OAuth2, $account->getAuthType());
        self::assertSame(MailProvider::Gmail, $account->getProvider());
        self::assertNull($account->getEncryptedPassword());
        self::assertSame(AccountStatus::Disconnected, $account->getStatus());

        $crawler = $client->followRedirect();
        $id = $account->getId()->toRfc4122();
        self::assertCount(1, $crawler->filter('form[action="/accounts/'.$id.'/oauth/connect"]'));
        self::assertStringContainsString('Verbinden', (string) $crawler->filter('main')->text());
        self::assertStringNotContainsString('Trennen', (string) $crawler->filter('main')->text());
    }

    public function testCreateOAuth2AccountRejectsNonOAuthProvider(): void
    {
        $client = $this->createAuthenticatedClient();
        $crawler = $client->request('GET', '/accounts/new');
        $token = $this->formToken($crawler);

        $client->request('POST', '/accounts/new', [
            'account_form' => [
                'name' => 'Invalid OAuth',
                'emailAddress' => 'invalid-oauth@example.com',
                'authType' => 'oauth2',
                'provider' => 'gmx',
                'imapHost' => 'imap.gmx.net',
                'imapPort' => '993',
                'imapTlsMode' => 'implicit',
                'smtpHost' => 'smtp.gmx.net',
                'smtpPort' => '587',
                'smtpTlsMode' => 'starttls',
                'password' => '',
                '_token' => $token,
            ],
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('OAuth2 wird nur für Gmail und Outlook unterstützt.', (string) $client->getResponse()->getContent());
        self::assertCount(0, $this->accountRepository()->findAll());
    }

    public function testEditSwitchPasswordToOAuth2ClearsCredentialsAndDisconnects(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount(password: 'old-secret', status: AccountStatus::Connected);
        $id = $account->getId()->toRfc4122();
        $crawler = $client->request('GET', '/accounts/'.$id.'/edit');
        $token = $this->formToken($crawler);

        $client->request('POST', '/accounts/'.$id.'/edit', [
            'account_form' => [
                'name' => 'Work Mail',
                'emailAddress' => 'work@example.com',
                'authType' => 'oauth2',
                'provider' => 'gmail',
                'imapHost' => 'imap.gmail.com',
                'imapPort' => '993',
                'imapTlsMode' => 'implicit',
                'smtpHost' => 'smtp.gmail.com',
                'smtpPort' => '587',
                'smtpTlsMode' => 'starttls',
                'keepCredentials' => '1',
                'password' => '',
                '_token' => $token,
            ],
        ]);

        self::assertResponseRedirects('/accounts');
        $this->entityManager()->clear();
        $reloaded = $this->accountRepository()->findOneById($id);
        self::assertNotNull($reloaded);
        self::assertSame(AuthType::OAuth2, $reloaded->getAuthType());
        self::assertSame(MailProvider::Gmail, $reloaded->getProvider());
        self::assertNull($reloaded->getEncryptedPassword());
        self::assertNull($reloaded->getEncryptedAccessToken());
        self::assertNull($reloaded->getEncryptedRefreshToken());
        self::assertSame(AccountStatus::Disconnected, $reloaded->getStatus());
        self::assertNull($reloaded->getLastSyncError());
    }

    public function testEditSwitchOAuth2ToPasswordRequiresPasswordAndClearsTokens(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createOAuthAccount();
        $id = $account->getId()->toRfc4122();
        $crawler = $client->request('GET', '/accounts/'.$id.'/edit');
        self::assertResponseIsSuccessful();
        self::assertNull($crawler->filter('input[name="account_form[keepCredentials]"]')->attr('checked'));
        self::assertCount(1, $crawler->filter('div.hidden[data-provider-preset-target="passwordFields"]'));
        $token = $this->formToken($crawler);

        $baseData = [
            'name' => 'OAuth Gmail',
            'emailAddress' => 'oauth@gmail.com',
            'authType' => 'password',
            'provider' => 'gmail',
            'imapHost' => 'imap.gmail.com',
            'imapPort' => '993',
            'imapTlsMode' => 'implicit',
            'smtpHost' => 'smtp.gmail.com',
            'smtpPort' => '587',
            'smtpTlsMode' => 'starttls',
        ];

        $client->request('POST', '/accounts/'.$id.'/edit', [
            'account_form' => $baseData + ['password' => '', '_token' => $token],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Bitte gib das Passwort ein.', (string) $client->getResponse()->getContent());

        $crawler = $client->request('GET', '/accounts/'.$id.'/edit');
        $token = $this->formToken($crawler);
        $client->request('POST', '/accounts/'.$id.'/edit', [
            'account_form' => $baseData + ['keepCredentials' => '1', 'password' => '', '_token' => $token],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Bitte gib das Passwort ein.', (string) $client->getResponse()->getContent());

        $crawler = $client->request('GET', '/accounts/'.$id.'/edit');
        $token = $this->formToken($crawler);
        $client->request('POST', '/accounts/'.$id.'/edit', [
            'account_form' => $baseData + ['password' => 'new-secret', '_token' => $token],
        ]);

        self::assertResponseRedirects('/accounts');
        $this->entityManager()->clear();
        $reloaded = $this->accountRepository()->findOneById($id);
        self::assertNotNull($reloaded);
        self::assertSame(AuthType::Password, $reloaded->getAuthType());
        self::assertSame('new-secret', $this->encryption()->decrypt((string) $reloaded->getEncryptedPassword()));
        self::assertNull($reloaded->getEncryptedAccessToken());
        self::assertNull($reloaded->getEncryptedRefreshToken());
        self::assertSame(AccountStatus::Disconnected, $reloaded->getStatus());
    }

    public function testEditSwitchOAuthProviderClearsTokensAndDisconnects(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createOAuthAccount();
        $id = $account->getId()->toRfc4122();
        $crawler = $client->request('GET', '/accounts/'.$id.'/edit');
        $token = $this->formToken($crawler);

        $client->request('POST', '/accounts/'.$id.'/edit', [
            'account_form' => [
                'name' => 'OAuth Outlook',
                'emailAddress' => 'oauth@outlook.example',
                'authType' => 'oauth2',
                'provider' => 'outlook',
                'imapHost' => 'outlook.office365.com',
                'imapPort' => '993',
                'imapTlsMode' => 'implicit',
                'smtpHost' => 'smtp.office365.com',
                'smtpPort' => '587',
                'smtpTlsMode' => 'starttls',
                'password' => '',
                '_token' => $token,
            ],
        ]);

        self::assertResponseRedirects('/accounts');
        $this->entityManager()->clear();
        $reloaded = $this->accountRepository()->findOneById($id);
        self::assertNotNull($reloaded);
        self::assertSame(MailProvider::Outlook, $reloaded->getProvider());
        self::assertSame(AuthType::OAuth2, $reloaded->getAuthType());
        self::assertNull($reloaded->getEncryptedAccessToken());
        self::assertNull($reloaded->getEncryptedRefreshToken());
        self::assertNull($reloaded->getTokenExpiresAt());
        self::assertSame(AccountStatus::Disconnected, $reloaded->getStatus());
        self::assertNull($reloaded->getLastSyncError());
    }

    public function testOAuthConnectRequiresCsrfAndRedirectsToProvider(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createOAuthAccount();
        $id = $account->getId()->toRfc4122();

        $client->request('GET', '/accounts/'.$id.'/oauth/connect');
        self::assertResponseStatusCodeSame(405);

        $client->request('POST', '/accounts/'.$id.'/oauth/connect', ['_csrf_token' => 'invalid-token']);
        self::assertResponseStatusCodeSame(403);

        $token = $this->accountToken($client, $id, 'oauth/connect');
        $client->request('POST', '/accounts/'.$id.'/oauth/connect', ['_csrf_token' => $token]);
        self::assertResponseRedirects();
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
        self::assertStringContainsString('code_challenge_method=S256', $location);
    }

    public function testOAuthAccountShowsNotConfiguredHintWhenProviderConfigIsMissing(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createOAuthAccount();
        $id = $account->getId()->toRfc4122();
        self::getContainer()->set(OAuthProviderConfigProvider::class, new OAuthProviderConfigProvider());

        $crawler = $client->request('GET', '/accounts');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form[action="/accounts/'.$id.'/oauth/connect"]'));
        self::assertCount(1, $crawler->filter('form[action="/accounts/'.$id.'/oauth/disconnect"]'));
        self::assertStringContainsString('OAuth2 ist für diesen Anbieter nicht konfiguriert.', (string) $crawler->filter('main')->text());
    }

    public function testOAuthDisconnectOnPasswordAccountShowsError(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createOAuthAccount();
        $id = $account->getId()->toRfc4122();
        $token = $this->accountToken($client, $id, 'oauth/disconnect');
        $this->entityManager()->clear();
        $changed = $this->accountRepository()->findOneById($id);
        self::assertNotNull($changed);
        $changed->setAuthType(AuthType::Password);
        $this->entityManager()->flush();

        $client->request('POST', '/accounts/'.$id.'/oauth/disconnect', ['_csrf_token' => $token]);
        self::assertResponseRedirects('/accounts');
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Dieses Konto ist nicht für OAuth2 eingerichtet.', (string) $crawler->filter('[role="alert"]')->text());
    }

    public function testUnknownAccountReturnsNotFound(): void
    {
        $client = $this->createAuthenticatedClient();

        $client->request('GET', '/accounts/01900000-0000-7000-8000-000000000000/edit');
        self::assertResponseStatusCodeSame(404);

        $client->request('GET', '/accounts/not-a-uuid/edit');
        self::assertResponseStatusCodeSame(404);

        $client->request('POST', '/accounts/not-a-uuid/delete', ['_csrf_token' => 'irrelevant']);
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

    private function createAccount(
        string $name = 'Work Mail',
        string $email = 'work@example.com',
        string $password = 'super-secret-password',
        AccountStatus $status = AccountStatus::Disconnected,
        ?string $lastSyncError = null,
    ): Account {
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
        $account->setEncryptedPassword($this->encryption()->encrypt($password));
        $account->setStatus($status);
        $account->setLastSyncError($lastSyncError);
        $this->entityManager()->persist($account);
        $this->entityManager()->flush();

        return $account;
    }

    private function createOAuthAccount(): Account
    {
        $account = new Account(
            name: 'OAuth Gmail',
            emailAddress: 'oauth@gmail.com',
            provider: MailProvider::Gmail,
            imapHost: 'imap.gmail.com',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmail.com',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
            authType: AuthType::OAuth2,
        );
        $account->setStatus(AccountStatus::Connected);
        $account->setEncryptedAccessToken($this->encryption()->encrypt('oauth-access-token'));
        $account->setEncryptedRefreshToken($this->encryption()->encrypt('oauth-refresh-token'));
        $account->setTokenExpiresAt(new \DateTimeImmutable('+1 hour'));
        $this->entityManager()->persist($account);
        $this->entityManager()->flush();

        return $account;
    }

    private function createMessage(Account $account, Folder $folder, int $uid, bool $isRead): Message
    {
        $message = new Message($account, $folder, $uid, isRead: $isRead);
        $this->entityManager()->persist($message);

        return $message;
    }

    private function formToken(\Symfony\Component\DomCrawler\Crawler $crawler): string
    {
        $token = $crawler->filter('form input[name="account_form[_token]"]')->attr('value');
        self::assertIsString($token);

        return $token;
    }

    private function accountToken(KernelBrowser $client, string $accountId, string $action): string
    {
        $crawler = $client->request('GET', '/accounts');
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('form[action="/accounts/'.$accountId.'/'.$action.'"] input[name="_csrf_token"]')->attr('value');
        self::assertIsString($token);

        return $token;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }

    private function encryption(): EncryptionService
    {
        $encryption = self::getContainer()->get(EncryptionService::class);
        self::assertInstanceOf(EncryptionService::class, $encryption);

        return $encryption;
    }

    private function accountRepository(): AccountRepository
    {
        $repository = $this->entityManager()->getRepository(Account::class);
        self::assertInstanceOf(AccountRepository::class, $repository);

        return $repository;
    }

    private function messengerQueueCount(): int
    {
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM messenger_messages');
        self::assertIsInt($count);

        return $count;
    }

    private function attachmentsDirectory(): string
    {
        $container = self::getContainer();
        $projectDir = $container->getParameter('kernel.project_dir');

        return $projectDir.'/var/attachments';
    }

    private function cleanupDatabase(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM attachment');
        $connection->executeStatement('DELETE FROM message');
        $connection->executeStatement('DELETE FROM folder');
        $connection->executeStatement('DELETE FROM account');
        $connection->executeStatement('DELETE FROM messenger_messages');
        $connection->executeStatement('DELETE FROM app_user');
        $rateLimiterPool = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterPool);
        $rateLimiterPool->clear();
    }
}
