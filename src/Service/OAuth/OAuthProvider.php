<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use App\Enum\MailProvider;

enum OAuthProvider: string
{
    case Google = 'google';
    case Microsoft = 'microsoft';

    public static function fromMailProvider(MailProvider $provider): ?self
    {
        return match ($provider) {
            MailProvider::Gmail => self::Google,
            MailProvider::Outlook => self::Microsoft,
            MailProvider::Gmx, MailProvider::Custom => null,
        };
    }

    public function mailProvider(): MailProvider
    {
        return match ($this) {
            self::Google => MailProvider::Gmail,
            self::Microsoft => MailProvider::Outlook,
        };
    }
}
