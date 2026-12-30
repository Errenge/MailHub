<?php

declare(strict_types=1);

namespace App\Enum;

enum MailProvider: string
{
    public const array MICROSOFT_CONSUMER_DOMAINS = [
        'outlook.com',
        'outlook.de',
        'outlook.at',
        'outlook.fr',
        'outlook.es',
        'outlook.it',
        'outlook.co.uk',
        'hotmail.com',
        'hotmail.de',
        'hotmail.at',
        'hotmail.fr',
        'hotmail.es',
        'hotmail.it',
        'hotmail.co.uk',
        'live.com',
        'live.de',
        'live.at',
        'live.fr',
        'live.es',
        'live.it',
        'live.co.uk',
        'live.ca',
        'msn.com',
    ];

    case Gmx = 'gmx';
    case Custom = 'custom';
    case Gmail = 'gmail';
    case Outlook = 'outlook';

    public function defaultImapHost(): ?string
    {
        return match ($this) {
            self::Gmx => 'imap.gmx.net',
            self::Gmail => 'imap.gmail.com',
            self::Outlook => 'outlook.office365.com',
            self::Custom => null,
        };
    }

    public function defaultImapPort(): int
    {
        return match ($this) {
            self::Gmx => 993,
            self::Custom => 993,
            self::Gmail => 993,
            self::Outlook => 993,
        };
    }

    public function defaultImapTlsMode(): TlsMode
    {
        return match ($this) {
            self::Gmx => TlsMode::Implicit,
            self::Custom => TlsMode::Implicit,
            self::Gmail => TlsMode::Implicit,
            self::Outlook => TlsMode::Implicit,
        };
    }

    public function defaultSmtpHost(?string $emailAddress = null): ?string
    {
        return match ($this) {
            self::Gmx => 'mail.gmx.net',
            self::Gmail => 'smtp.gmail.com',
            self::Outlook => self::isMicrosoftConsumerAddress($emailAddress) ? 'smtp-mail.outlook.com' : 'smtp.office365.com',
            self::Custom => null,
        };
    }

    public static function isMicrosoftConsumerAddress(?string $emailAddress): bool
    {
        if (null === $emailAddress || '' === trim($emailAddress)) {
            return false;
        }

        $domain = strtolower(substr(strrchr(trim($emailAddress), '@') ?: '', 1));

        return \in_array($domain, self::MICROSOFT_CONSUMER_DOMAINS, true);
    }

    public function defaultSmtpPort(): int
    {
        return match ($this) {
            self::Gmx => 587,
            self::Custom => 587,
            self::Gmail => 587,
            self::Outlook => 587,
        };
    }

    public function defaultSmtpTlsMode(): TlsMode
    {
        return match ($this) {
            self::Gmx => TlsMode::Starttls,
            self::Custom => TlsMode::Starttls,
            self::Gmail => TlsMode::Starttls,
            self::Outlook => TlsMode::Starttls,
        };
    }

    public function supportsOAuth2(): bool
    {
        return \in_array($this, [self::Gmail, self::Outlook], true);
    }
}
