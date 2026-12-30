<?php

declare(strict_types=1);

namespace App\Tests\Enum;

use App\Enum\MailProvider;
use App\Enum\TlsMode;
use PHPUnit\Framework\TestCase;

final class MailProviderTest extends TestCase
{
    public function testProviderPresetsUseOfficialHostsPortsAndTlsModes(): void
    {
        self::assertSame('imap.gmx.net', MailProvider::Gmx->defaultImapHost());
        self::assertSame(993, MailProvider::Gmx->defaultImapPort());
        self::assertSame(TlsMode::Implicit, MailProvider::Gmx->defaultImapTlsMode());
        self::assertSame('mail.gmx.net', MailProvider::Gmx->defaultSmtpHost('user@gmx.de'));
        self::assertSame(587, MailProvider::Gmx->defaultSmtpPort());
        self::assertSame(TlsMode::Starttls, MailProvider::Gmx->defaultSmtpTlsMode());

        self::assertSame('imap.gmail.com', MailProvider::Gmail->defaultImapHost());
        self::assertSame(993, MailProvider::Gmail->defaultImapPort());
        self::assertSame(TlsMode::Implicit, MailProvider::Gmail->defaultImapTlsMode());
        self::assertSame('smtp.gmail.com', MailProvider::Gmail->defaultSmtpHost('user@gmail.com'));
        self::assertSame(587, MailProvider::Gmail->defaultSmtpPort());
        self::assertSame(TlsMode::Starttls, MailProvider::Gmail->defaultSmtpTlsMode());

        self::assertSame('outlook.office365.com', MailProvider::Outlook->defaultImapHost());
        self::assertSame(993, MailProvider::Outlook->defaultImapPort());
        self::assertSame(TlsMode::Implicit, MailProvider::Outlook->defaultImapTlsMode());
        self::assertSame('smtp.office365.com', MailProvider::Outlook->defaultSmtpHost('user@contoso.com'));
        self::assertSame(587, MailProvider::Outlook->defaultSmtpPort());
        self::assertSame(TlsMode::Starttls, MailProvider::Outlook->defaultSmtpTlsMode());

        self::assertNull(MailProvider::Custom->defaultImapHost());
        self::assertSame(993, MailProvider::Custom->defaultImapPort());
        self::assertSame(TlsMode::Implicit, MailProvider::Custom->defaultImapTlsMode());
        self::assertNull(MailProvider::Custom->defaultSmtpHost('user@example.com'));
        self::assertSame(587, MailProvider::Custom->defaultSmtpPort());
        self::assertSame(TlsMode::Starttls, MailProvider::Custom->defaultSmtpTlsMode());
    }

    public function testOutlookConsumerAddressesUseConsumerSmtpHost(): void
    {
        foreach (['user@outlook.com', 'user@hotmail.de', 'user@hotmail.it', 'user@live.es', 'user@live.com', 'user@msn.com', 'USER@Outlook.FR'] as $email) {
            self::assertSame('smtp-mail.outlook.com', MailProvider::Outlook->defaultSmtpHost($email), $email);
            self::assertTrue(MailProvider::isMicrosoftConsumerAddress($email), $email);
        }

        foreach (['user@contoso.com', 'user@outlook.example', '', null] as $email) {
            self::assertSame('smtp.office365.com', MailProvider::Outlook->defaultSmtpHost($email), (string) $email);
            self::assertFalse(MailProvider::isMicrosoftConsumerAddress($email), (string) $email);
        }
    }

    public function testOAuth2SupportIsLimitedToGmailAndOutlook(): void
    {
        self::assertTrue(MailProvider::Gmail->supportsOAuth2());
        self::assertTrue(MailProvider::Outlook->supportsOAuth2());
        self::assertFalse(MailProvider::Gmx->supportsOAuth2());
        self::assertFalse(MailProvider::Custom->supportsOAuth2());
    }
}
