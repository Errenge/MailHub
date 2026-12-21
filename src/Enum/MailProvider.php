<?php

declare(strict_types=1);

namespace App\Enum;

enum MailProvider: string
{
    case Gmx = 'gmx';
    case Custom = 'custom';

    public function defaultImapHost(): ?string
    {
        return match ($this) {
            self::Gmx => 'imap.gmx.net',
            self::Custom => null,
        };
    }

    public function defaultImapPort(): int
    {
        return match ($this) {
            self::Gmx => 993,
            self::Custom => 993,
        };
    }

    public function defaultImapTlsMode(): TlsMode
    {
        return match ($this) {
            self::Gmx => TlsMode::Implicit,
            self::Custom => TlsMode::Implicit,
        };
    }

    public function defaultSmtpHost(): ?string
    {
        return match ($this) {
            self::Gmx => 'smtp.gmx.net',
            self::Custom => null,
        };
    }

    public function defaultSmtpPort(): int
    {
        return match ($this) {
            self::Gmx => 587,
            self::Custom => 587,
        };
    }

    public function defaultSmtpTlsMode(): TlsMode
    {
        return match ($this) {
            self::Gmx => TlsMode::Starttls,
            self::Custom => TlsMode::Starttls,
        };
    }
}
