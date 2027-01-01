<?php

declare(strict_types=1);

namespace App\Dev;

/**
 * Local development account for the one-click login button (dev/test only).
 *
 * The account is created automatically on quick login and must never exist or
 * be usable in production.
 */
final class DevAccount
{
    public const string EMAIL = 'dev@mailhub.local';
    public const string NAME = 'Dev-Admin';
    public const string QUICK_LOGIN_TOKEN_ATTRIBUTE = 'dev_quick_login';

    public static function isAllowedEnvironment(string $environment): bool
    {
        return \in_array($environment, ['dev', 'test'], true);
    }

    public static function isQuickLoginEnabled(string $environment, bool $enabled): bool
    {
        return $enabled && self::isAllowedEnvironment($environment);
    }
}
