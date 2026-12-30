<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Account;
use App\Enum\AccountStatus;
use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

final class AccountTest extends TestCase
{
    public function testConstructorSetsDefaults(): void
    {
        $createdAt = new \DateTimeImmutable('2026-12-21 10:00:00');
        $account = $this->createAccount(createdAt: $createdAt);

        self::assertTrue(Uuid::isValid($account->getId()->toRfc4122()));
        self::assertInstanceOf(UuidV7::class, $account->getId());
        self::assertSame('Private Mail', $account->getName());
        self::assertSame('user@example.com', $account->getEmailAddress());
        self::assertSame(MailProvider::Gmx, $account->getProvider());
        self::assertSame('imap.gmx.net', $account->getImapHost());
        self::assertSame(993, $account->getImapPort());
        self::assertSame(TlsMode::Implicit, $account->getImapTlsMode());
        self::assertSame('smtp.gmx.net', $account->getSmtpHost());
        self::assertSame(587, $account->getSmtpPort());
        self::assertSame(TlsMode::Starttls, $account->getSmtpTlsMode());
        self::assertSame(AuthType::Password, $account->getAuthType());
        self::assertSame(AccountStatus::Disconnected, $account->getStatus());
        self::assertNull($account->getEncryptedPassword());
        self::assertNull($account->getEncryptedAccessToken());
        self::assertNull($account->getEncryptedRefreshToken());
        self::assertNull($account->getTokenExpiresAt());
        self::assertSame(0, $account->getTokenRefreshFailureCount());
        self::assertNull($account->getTokenRefreshRetryAt());
        self::assertNull($account->getLastSyncedAt());
        self::assertNull($account->getLastSyncError());
        self::assertSame($createdAt, $account->getCreatedAt());
        self::assertSame($createdAt, $account->getUpdatedAt());
    }

    public function testToStringContainsNoCredentials(): void
    {
        $account = $this->createAccount();
        $account->setEncryptedPassword('encrypted-value');

        self::assertSame('Private Mail <user@example.com>', (string) $account);
    }

    public function testClearCredentialsRemovesAllSecretFields(): void
    {
        $account = $this->createAccount();
        $account->setEncryptedPassword('encrypted-password');
        $account->setEncryptedAccessToken('encrypted-access');
        $account->setEncryptedRefreshToken('encrypted-refresh');
        $account->setTokenExpiresAt(new \DateTimeImmutable('+1 hour'));
        $account->setTokenRefreshFailureCount(3);
        $account->setTokenRefreshRetryAt(new \DateTimeImmutable('+5 minutes'));

        $account->clearCredentials();

        self::assertNull($account->getEncryptedPassword());
        self::assertNull($account->getEncryptedAccessToken());
        self::assertNull($account->getEncryptedRefreshToken());
        self::assertNull($account->getTokenExpiresAt());
        self::assertSame(0, $account->getTokenRefreshFailureCount());
        self::assertNull($account->getTokenRefreshRetryAt());
    }

    public function testSettingSameAuthTypeKeepsCredentials(): void
    {
        $account = $this->createAccount();
        $account->setEncryptedPassword('encrypted-password');

        $account->setAuthType(AuthType::Password);

        self::assertSame('encrypted-password', $account->getEncryptedPassword());
    }

    public function testSwitchingAuthTypeClearsCredentialsAndRefreshState(): void
    {
        $account = $this->createAccount();
        $account->setEncryptedPassword('encrypted-password');
        $account->setEncryptedAccessToken('encrypted-access');
        $account->setEncryptedRefreshToken('encrypted-refresh');
        $account->setTokenExpiresAt(new \DateTimeImmutable('+1 hour'));
        $account->setTokenRefreshFailureCount(2);
        $account->setTokenRefreshRetryAt(new \DateTimeImmutable('+5 minutes'));

        $account->setAuthType(AuthType::OAuth2);

        self::assertSame(AuthType::OAuth2, $account->getAuthType());
        self::assertNull($account->getEncryptedPassword());
        self::assertNull($account->getEncryptedAccessToken());
        self::assertNull($account->getEncryptedRefreshToken());
        self::assertNull($account->getTokenExpiresAt());
        self::assertSame(0, $account->getTokenRefreshFailureCount());
        self::assertNull($account->getTokenRefreshRetryAt());
    }

    public function testRejectsNegativeTokenRefreshFailureCount(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->createAccount()->setTokenRefreshFailureCount(-1);
    }

    public function testDebugInfoDoesNotExposeEncryptedCredentials(): void
    {
        $account = $this->createAccount();
        $account->setEncryptedPassword('encrypted-password');
        $account->setEncryptedAccessToken('encrypted-access');
        $account->setEncryptedRefreshToken('encrypted-refresh');

        ob_start();
        var_dump($account);
        $varDump = (string) ob_get_clean();
        $printR = print_r($account, true);

        foreach ([$varDump, $printR] as $output) {
            self::assertStringNotContainsString('encrypted-password', $output);
            self::assertStringNotContainsString('encrypted-access', $output);
            self::assertStringNotContainsString('encrypted-refresh', $output);
        }
    }

    public function testLastSyncErrorIsTruncatedTo500Characters(): void
    {
        $account = $this->createAccount();
        $account->setLastSyncError(str_repeat('x', 600));

        self::assertSame(500, mb_strlen((string) $account->getLastSyncError()));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideInvalidEmailAddresses(): iterable
    {
        yield 'missing at sign' => ['invalid'];
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('a', 315).'@example.com'];
    }

    #[DataProvider('provideInvalidEmailAddresses')]
    public function testRejectsInvalidEmailAddress(string $email): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Account(
            name: 'Private Mail',
            emailAddress: $email,
            provider: MailProvider::Custom,
            imapHost: 'imap.example.com',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.example.com',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
    }

    public function testRejectsEmptyName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Account(
            name: '   ',
            emailAddress: 'user@example.com',
            provider: MailProvider::Gmx,
            imapHost: 'imap.gmx.net',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmx.net',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
    }

    public function testRejectsInvalidHost(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->createAccount()->setImapHost("imap example.com\n");
    }

    /**
     * @return iterable<string, array{0: int}>
     */
    public static function provideInvalidPorts(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'too high' => [65536];
    }

    #[DataProvider('provideInvalidPorts')]
    public function testRejectsInvalidPort(int $port): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->createAccount()->setSmtpPort($port);
    }

    public function testSettersUpdateConnectionAndSyncState(): void
    {
        $account = $this->createAccount();
        $syncedAt = new \DateTimeImmutable('2026-12-21 12:00:00');

        $account->setName('Updated Mail');
        $account->setEmailAddress('updated@example.com');
        $account->setProvider(MailProvider::Custom);
        $account->setImapHost('imap.example.com');
        $account->setImapPort(143);
        $account->setImapTlsMode(TlsMode::Starttls);
        $account->setSmtpHost('smtp.example.com');
        $account->setSmtpPort(465);
        $account->setSmtpTlsMode(TlsMode::Implicit);
        $account->setStatus(AccountStatus::Connected);
        $account->setLastSyncedAt($syncedAt);
        $account->setLastSyncError('Temporary failure');

        self::assertSame('Updated Mail', $account->getName());
        self::assertSame('updated@example.com', $account->getEmailAddress());
        self::assertSame(MailProvider::Custom, $account->getProvider());
        self::assertSame('imap.example.com', $account->getImapHost());
        self::assertSame(143, $account->getImapPort());
        self::assertSame(TlsMode::Starttls, $account->getImapTlsMode());
        self::assertSame('smtp.example.com', $account->getSmtpHost());
        self::assertSame(465, $account->getSmtpPort());
        self::assertSame(TlsMode::Implicit, $account->getSmtpTlsMode());
        self::assertSame(AccountStatus::Connected, $account->getStatus());
        self::assertSame($syncedAt, $account->getLastSyncedAt());
        self::assertSame('Temporary failure', $account->getLastSyncError());
    }

    private function createAccount(?\DateTimeImmutable $createdAt = null): Account
    {
        return new Account(
            name: 'Private Mail',
            emailAddress: 'user@example.com',
            provider: MailProvider::Gmx,
            imapHost: 'imap.gmx.net',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmx.net',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
            createdAt: $createdAt,
        );
    }
}
