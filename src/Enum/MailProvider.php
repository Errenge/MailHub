<?php

declare(strict_types=1);

namespace App\Enum;

enum MailProvider: string
{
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

    public function defaultSmtpHost(): ?string
    {
        return match ($this) {
            self::Gmx => 'smtp.gmx.net',
            self::Gmail => 'smtp.gmail.com',
            self::Outlook => 'smtp.office365.com',
            self::Custom => null,
        };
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
