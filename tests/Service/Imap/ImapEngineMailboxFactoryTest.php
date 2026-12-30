<?php

declare(strict_types=1);

namespace App\Tests\Service\Imap;

use App\Entity\Account;
use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use App\Service\Imap\ImapEngineMailboxFactory;
use App\Service\Imap\MailboxWithUidExpunge;
use App\Service\Imap\SafeImapConnection;
use App\Tests\Support\RecordingFakeStream;
use DirectoryTree\ImapEngine\Connection\ConnectionInterface;
use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\Connection\ImapParser;
use DirectoryTree\ImapEngine\Connection\ImapTokenizer;
use DirectoryTree\ImapEngine\Mailbox;
use PHPUnit\Framework\TestCase;

final class ImapEngineMailboxFactoryTest extends TestCase
{
    public function testCreatesImplicitTlsMailboxWithCertificateValidation(): void
    {
        $account = $this->createAccount(TlsMode::Implicit, 993);
        $factory = new ImapEngineMailboxFactory();

        $mailbox = $factory->create($account, 'mail-password');

        self::assertInstanceOf(Mailbox::class, $mailbox);
        self::assertInstanceOf(MailboxWithUidExpunge::class, $mailbox);
        self::assertSame('imap.example.com', $mailbox->config('host'));
        self::assertSame(993, $mailbox->config('port'));
        self::assertSame('ssl', $mailbox->config('encryption'));
        self::assertTrue($mailbox->config('validate_cert'));
        self::assertSame(15, $mailbox->config('timeout'));
        self::assertFalse($mailbox->config('debug'));
        self::assertSame('user@example.com', $mailbox->config('username'));
        self::assertSame('mail-password', $mailbox->config('password'));
        self::assertSame('plain', $mailbox->config('authentication'));
    }

    public function testCreatesOAuthMailboxWithXoauth2Authentication(): void
    {
        $account = new Account(
            name: 'OAuth Mail',
            emailAddress: 'user@gmail.com',
            provider: MailProvider::Gmail,
            imapHost: 'imap.gmail.com',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmail.com',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
            authType: AuthType::OAuth2,
        );
        $factory = new ImapEngineMailboxFactory();

        $mailbox = $factory->create($account, 'oauth-access-token');

        self::assertSame('imap.gmail.com', $mailbox->config('host'));
        self::assertSame('user@gmail.com', $mailbox->config('username'));
        self::assertSame('oauth-access-token', $mailbox->config('password'));
        self::assertSame('oauth', $mailbox->config('authentication'));
        self::assertTrue($mailbox->config('validate_cert'));
        self::assertFalse($mailbox->config('debug'));

        $stream = new RecordingFakeStream();
        $stream->open();
        $stream->feed(['TAG1 OK Success']);
        $connection = new SafeImapConnection($stream);
        $setParser = new \ReflectionMethod(ImapConnection::class, 'setParser');
        $setParser->invoke($connection, new ImapParser(new ImapTokenizer($stream)));
        $connectionProperty = new \ReflectionProperty(Mailbox::class, 'connection');
        $connectionProperty->setValue($mailbox, $connection);
        $authenticate = new \ReflectionMethod(Mailbox::class, 'authenticate');
        $authenticate->invoke($mailbox);

        $credentials = base64_encode("user=user@gmail.com\1auth=Bearer oauth-access-token\1\1");
        self::assertSame(
            ['TAG1 AUTHENTICATE XOAUTH2 '.$credentials."\r\n"],
            $stream->writtenLines(),
        );
    }

    public function testCreatesStartTlsMailboxWithConfiguredTimeout(): void
    {
        $account = $this->createAccount(TlsMode::Starttls, 143);
        $factory = new ImapEngineMailboxFactory(5);

        $mailbox = $factory->create($account, 'mail-password');

        self::assertSame('starttls', $mailbox->config('encryption'));
        self::assertTrue($mailbox->config('validate_cert'));
        self::assertSame(5, $mailbox->config('timeout'));
    }

    public function testMailboxCreatesSafeImapConnection(): void
    {
        $mailbox = new class(['debug' => false]) extends MailboxWithUidExpunge {
            public function createSafeConnectionForTest(): ConnectionInterface
            {
                return $this->createConnection();
            }
        };

        self::assertInstanceOf(SafeImapConnection::class, $mailbox->createSafeConnectionForTest());
    }

    /**
     * @return iterable<string, array{0: int}>
     */
    public static function provideInvalidTimeouts(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-5];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideInvalidTimeouts')]
    public function testRejectsNonPositiveTimeout(int $timeout): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ImapEngineMailboxFactory($timeout);
    }

    private function createAccount(TlsMode $tlsMode, int $port): Account
    {
        return new Account(
            name: 'Factory Mail',
            emailAddress: 'user@example.com',
            provider: MailProvider::Custom,
            imapHost: 'imap.example.com',
            imapPort: $port,
            imapTlsMode: $tlsMode,
            smtpHost: 'smtp.example.com',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
    }
}
