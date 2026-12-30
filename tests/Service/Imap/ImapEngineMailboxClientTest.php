<?php

declare(strict_types=1);

namespace App\Tests\Service\Imap;

use App\Entity\Account;
use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use App\Service\Crypto\EncryptionService;
use App\Service\Imap\DemoMailboxSession;
use App\Service\Imap\Exception\ImapAuthenticationException;
use App\Service\Imap\Exception\ImapConnectionException;
use App\Service\Imap\Exception\ImapOperationException;
use App\Service\Imap\ImapEngineMailboxClient;
use App\Service\Imap\RemoteFolder;
use App\Service\OAuth\Exception\OAuthReconnectRequiredException;
use App\Service\OAuth\Exception\OAuthTransientException;
use App\Tests\Support\FakeMailboxFactory;
use App\Tests\Support\FakeOAuthAccessTokenProvider;
use DirectoryTree\ImapEngine\Collections\FolderCollection;
use DirectoryTree\ImapEngine\Connection\ImapCommand;
use DirectoryTree\ImapEngine\Connection\Responses\TaggedResponse;
use DirectoryTree\ImapEngine\Connection\Tokens\Atom;
use DirectoryTree\ImapEngine\Exceptions\Exception as EngineException;
use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionFailedException;
use DirectoryTree\ImapEngine\Exceptions\ImapResponseException;
use DirectoryTree\ImapEngine\FolderRepositoryInterface;
use DirectoryTree\ImapEngine\MailboxInterface;
use DirectoryTree\ImapEngine\Testing\FakeFolder;
use DirectoryTree\ImapEngine\Testing\FakeMailbox;
use PHPUnit\Framework\TestCase;

final class ImapEngineMailboxClientTest extends TestCase
{
    private const VALID_KEY = 'dGVzdC1vbmx5LWVuY3J5cHRpb24ta2V5LTMyYnl0ZXM=';

    public function testListsFoldersAndDecryptsPasswordForFactory(): void
    {
        $encryption = new EncryptionService(self::VALID_KEY);
        $account = $this->createAccount($encryption->encrypt('mail-password'));
        $mailbox = new FakeMailbox(
            folders: [
                new FakeFolder('INBOX', ['\HasNoChildren'], [], '/'),
                new FakeFolder('Sent Items', ['\Sent', '\HasNoChildren'], [], '/'),
            ],
            capabilities: ['IMAP4rev1', 'IDLE'],
        );
        $factory = new FakeMailboxFactory($mailbox);
        $client = new ImapEngineMailboxClient($encryption, $factory);

        $folders = $client->listFolders($account);

        self::assertSame($account, $factory->lastAccount);
        self::assertSame('mail-password', $factory->lastPassword);
        self::assertCount(2, $folders);
        self::assertInstanceOf(RemoteFolder::class, $folders[0]);
        self::assertSame('INBOX', $folders[0]->path);
        self::assertSame('INBOX', $folders[0]->name);
        self::assertSame('/', $folders[0]->delimiter);
        self::assertSame(['\HasNoChildren'], $folders[0]->flags);
        self::assertSame('Sent Items', $folders[1]->path);
        self::assertSame(['\Sent', '\HasNoChildren'], $folders[1]->flags);
        self::assertTrue($folders[1]->hasFlag('\sent'));
    }

    public function testOAuthAccountUsesValidAccessTokenForMailboxFactory(): void
    {
        $encryption = new EncryptionService(self::VALID_KEY);
        $account = $this->createOAuthAccount('oauth@mailhub.test');
        $mailbox = new FakeMailbox(folders: [new FakeFolder('INBOX', ['\HasNoChildren'], [], '/')]);
        $factory = new FakeMailboxFactory($mailbox);
        $tokens = new FakeOAuthAccessTokenProvider();
        $tokens->token = 'oauth-access-token';
        $client = new ImapEngineMailboxClient($encryption, $factory, 'test', $tokens);

        $folders = $client->listFolders($account);

        self::assertSame($account, $tokens->lastAccount);
        self::assertSame(1, $tokens->calls);
        self::assertSame($account, $factory->lastAccount);
        self::assertSame('oauth-access-token', $factory->lastPassword);
        self::assertCount(1, $folders);
        self::assertNotInstanceOf(DemoMailboxSession::class, $client->openSession($account));
    }

    public function testOAuthReconnectRequiredIsMappedToAuthenticationError(): void
    {
        $encryption = new EncryptionService(self::VALID_KEY);
        $account = $this->createOAuthAccount();
        $factory = new FakeMailboxFactory(new FakeMailbox());
        $tokens = new FakeOAuthAccessTokenProvider();
        $tokens->exception = new OAuthReconnectRequiredException();
        $client = new ImapEngineMailboxClient($encryption, $factory, 'prod', $tokens);

        try {
            $client->listFolders($account);
            self::fail('Expected ImapAuthenticationException.');
        } catch (ImapAuthenticationException $exception) {
            self::assertSame('OAUTH_RECONNECT_REQUIRED', $exception->getErrorCode());
            self::assertSame('OAuth authentication failed.', $exception->getMessage());
            self::assertStringNotContainsString('oauth-access-token', $exception->getMessage());
        }

        self::assertNull($factory->lastAccount);
    }

    public function testOAuthTransientFailureIsMappedWithRetryableCode(): void
    {
        $encryption = new EncryptionService(self::VALID_KEY);
        $account = $this->createOAuthAccount();
        $factory = new FakeMailboxFactory(new FakeMailbox());
        $tokens = new FakeOAuthAccessTokenProvider();
        $tokens->exception = new OAuthTransientException('OAuth token refresh failed.', 'OAUTH_REFRESH_FAILED');
        $client = new ImapEngineMailboxClient($encryption, $factory, 'prod', $tokens);

        try {
            $client->listFolders($account);
            self::fail('Expected ImapAuthenticationException.');
        } catch (ImapAuthenticationException $exception) {
            self::assertSame('OAUTH_REFRESH_FAILED', $exception->getErrorCode());
            self::assertStringNotContainsString('oauth-access-token', $exception->getMessage());
        }

        self::assertNull($factory->lastAccount);
    }

    public function testOAuthAccountWithoutTokenProviderIsRejected(): void
    {
        $encryption = new EncryptionService(self::VALID_KEY);
        $account = $this->createOAuthAccount();
        $client = new ImapEngineMailboxClient($encryption, new FakeMailboxFactory(new FakeMailbox()));

        try {
            $client->listFolders($account);
            self::fail('Expected ImapAuthenticationException.');
        } catch (ImapAuthenticationException $exception) {
            self::assertSame('IMAP_AUTH_TYPE_UNSUPPORTED', $exception->getErrorCode());
        }
    }

    public function testDisconnectsAfterSuccessfulFolderList(): void
    {
        $encryption = new EncryptionService(self::VALID_KEY);
        $account = $this->createAccount($encryption->encrypt('mail-password'));
        $folderRepository = $this->createStub(FolderRepositoryInterface::class);
        $folderRepository->method('get')->willReturn(new FolderCollection([
            new FakeFolder('INBOX', ['\HasNoChildren'], [], '/'),
        ]));
        $mailbox = $this->createMock(MailboxInterface::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('folders')->willReturn($folderRepository);
        $mailbox->expects(self::once())->method('disconnect');
        $client = new ImapEngineMailboxClient($encryption, new FakeMailboxFactory($mailbox));

        $folders = $client->listFolders($account);

        self::assertCount(1, $folders);
        self::assertSame('INBOX', $folders[0]->path);
    }

    public function testRejectsMissingCredentials(): void
    {
        $encryption = new EncryptionService(self::VALID_KEY);
        $account = $this->createAccount(null);
        $factory = new FakeMailboxFactory(new FakeMailbox());
        $client = new ImapEngineMailboxClient($encryption, $factory);

        try {
            $client->listFolders($account);
            self::fail('Expected ImapAuthenticationException.');
        } catch (ImapAuthenticationException $exception) {
            self::assertSame('IMAP_CREDENTIALS_MISSING', $exception->getErrorCode());
            self::assertSame('No credentials stored for this account.', $exception->getMessage());
        }

        self::assertNull($factory->lastAccount);
    }

    public function testRejectsUndecryptableCredentials(): void
    {
        $encryption = new EncryptionService(self::VALID_KEY);
        $otherEncryption = new EncryptionService(base64_encode(str_repeat('x', 32)));
        $account = $this->createAccount($otherEncryption->encrypt('mail-password'));
        $factory = new FakeMailboxFactory(new FakeMailbox());
        $client = new ImapEngineMailboxClient($encryption, $factory);

        try {
            $client->listFolders($account);
            self::fail('Expected ImapAuthenticationException.');
        } catch (ImapAuthenticationException $exception) {
            self::assertSame('IMAP_CREDENTIALS_INVALID', $exception->getErrorCode());
            self::assertStringNotContainsString('mail-password', $exception->getMessage());
        }

        self::assertNull($factory->lastAccount);
    }

    public function testMapsConnectionFailure(): void
    {
        $encryption = new EncryptionService(self::VALID_KEY);
        $account = $this->createAccount($encryption->encrypt('mail-password'));
        $mailbox = $this->createMock(MailboxInterface::class);
        $mailbox->method('connect')->willThrowException(new ImapConnectionFailedException('Connection refused'));
        $mailbox->expects(self::once())->method('disconnect');
        $client = new ImapEngineMailboxClient($encryption, new FakeMailboxFactory($mailbox));

        try {
            $client->listFolders($account);
            self::fail('Expected ImapConnectionException.');
        } catch (ImapConnectionException $exception) {
            self::assertSame('IMAP_CONNECTION_FAILED', $exception->getErrorCode());
            self::assertSame('Could not connect to the IMAP server.', $exception->getMessage());
            self::assertInstanceOf(ImapConnectionFailedException::class, $exception->getPrevious());
            self::assertStringNotContainsString('mail-password', $exception->getMessage());
        }
    }

    public function testMapsAuthenticationFailure(): void
    {
        $encryption = new EncryptionService(self::VALID_KEY);
        $account = $this->createAccount($encryption->encrypt('mail-password'));
        $mailbox = $this->createMock(MailboxInterface::class);
        $mailbox->method('connect')->willThrowException($this->commandException('LOGIN'));
        $mailbox->expects(self::once())->method('disconnect');
        $client = new ImapEngineMailboxClient($encryption, new FakeMailboxFactory($mailbox));

        try {
            $client->listFolders($account);
            self::fail('Expected ImapAuthenticationException.');
        } catch (ImapAuthenticationException $exception) {
            self::assertSame('IMAP_AUTHENTICATION_FAILED', $exception->getErrorCode());
            self::assertSame('IMAP authentication failed.', $exception->getMessage());
            self::assertStringNotContainsString('mail-password', $exception->getMessage());
        }
    }

    public function testMapsStartTlsFailureToConnectionError(): void
    {
        $encryption = new EncryptionService(self::VALID_KEY);
        $account = $this->createAccount($encryption->encrypt('mail-password'));
        $mailbox = $this->createMock(MailboxInterface::class);
        $mailbox->method('connect')->willThrowException($this->commandException('STARTTLS'));
        $mailbox->expects(self::once())->method('disconnect');
        $client = new ImapEngineMailboxClient($encryption, new FakeMailboxFactory($mailbox));

        try {
            $client->listFolders($account);
            self::fail('Expected ImapConnectionException.');
        } catch (ImapConnectionException $exception) {
            self::assertSame('IMAP_TLS_FAILED', $exception->getErrorCode());
            self::assertSame('Could not establish a secure IMAP connection.', $exception->getMessage());
            self::assertStringNotContainsString('mail-password', $exception->getMessage());
        }
    }

    public function testMapsProtocolFailureDuringConnectToConnectionError(): void
    {
        $encryption = new EncryptionService(self::VALID_KEY);
        $account = $this->createAccount($encryption->encrypt('mail-password'));
        $mailbox = $this->createMock(MailboxInterface::class);
        $mailbox->method('connect')->willThrowException(new ImapResponseException('Unexpected response'));
        $mailbox->expects(self::once())->method('disconnect');
        $client = new ImapEngineMailboxClient($encryption, new FakeMailboxFactory($mailbox));

        try {
            $client->listFolders($account);
            self::fail('Expected ImapConnectionException.');
        } catch (ImapConnectionException $exception) {
            self::assertSame('IMAP_CONNECTION_FAILED', $exception->getErrorCode());
            self::assertSame('Could not connect to the IMAP server.', $exception->getMessage());
        }
    }

    public function testMapsFolderListFailure(): void
    {
        $encryption = new EncryptionService(self::VALID_KEY);
        $account = $this->createAccount($encryption->encrypt('mail-password'));
        $folders = $this->createStub(FolderRepositoryInterface::class);
        $folders->method('get')->willThrowException(new EngineException('LIST failed'));
        $mailbox = $this->createMock(MailboxInterface::class);
        $mailbox->expects(self::once())->method('connect');
        $mailbox->method('folders')->willReturn($folders);
        $mailbox->expects(self::once())->method('disconnect');
        $client = new ImapEngineMailboxClient($encryption, new FakeMailboxFactory($mailbox));

        try {
            $client->listFolders($account);
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_FOLDER_LIST_FAILED', $exception->getErrorCode());
            self::assertSame('Could not retrieve IMAP folders.', $exception->getMessage());
        }
    }

    public function testWrapsDemoAccountsOnlyInDevAndTest(): void
    {
        $encryption = new EncryptionService(self::VALID_KEY);
        $account = $this->createAccount($encryption->encrypt('mail-password'), 'demo.gmx@mailhub.test');
        $nonDemoAccount = $this->createAccount($encryption->encrypt('mail-password'), 'user@example.com');
        $mailbox = new FakeMailbox();
        $devClient = new ImapEngineMailboxClient($encryption, new FakeMailboxFactory($mailbox), 'dev');
        $testClient = new ImapEngineMailboxClient($encryption, new FakeMailboxFactory($mailbox), 'test');
        $prodClient = new ImapEngineMailboxClient($encryption, new FakeMailboxFactory($mailbox), 'prod');

        self::assertInstanceOf(DemoMailboxSession::class, $devClient->openSession($account));
        self::assertInstanceOf(DemoMailboxSession::class, $testClient->openSession($account));
        self::assertNotInstanceOf(DemoMailboxSession::class, $devClient->openSession($nonDemoAccount));
        self::assertNotInstanceOf(DemoMailboxSession::class, $prodClient->openSession($account));
    }

    private function commandException(string $command): ImapCommandException
    {
        return ImapCommandException::make(
            new ImapCommand('T1', $command, []),
            new TaggedResponse([new Atom('T1'), new Atom('NO'), new Atom('Failed')]),
        );
    }

    private function createAccount(?string $encryptedPassword, string $emailAddress = 'user@example.com'): Account
    {
        $account = new Account(
            name: 'Test Mail',
            emailAddress: $emailAddress,
            provider: MailProvider::Gmx,
            imapHost: 'imap.gmx.net',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmx.net',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
        $account->setEncryptedPassword($encryptedPassword);

        return $account;
    }

    private function createOAuthAccount(string $emailAddress = 'user@example.com'): Account
    {
        return new Account(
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
    }
}
