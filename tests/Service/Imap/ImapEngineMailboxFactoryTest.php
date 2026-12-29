<?php

declare(strict_types=1);

namespace App\Tests\Service\Imap;

use App\Entity\Account;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use App\Service\Imap\ImapEngineMailboxFactory;
use App\Service\Imap\MailboxWithUidExpunge;
use App\Service\Imap\SafeImapConnection;
use DirectoryTree\ImapEngine\Connection\ConnectionInterface;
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
