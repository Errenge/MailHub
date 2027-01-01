<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\User;

/**
 * Marks a test user as two-factor enabled so authenticated controller tests
 * pass the mandatory 2FA setup gate. The encrypted secret is a dummy value;
 * these tests never verify a TOTP code.
 */
final class TwoFactorTestUser
{
    public static function enable(User $user): User
    {
        $user->setEncryptedTotpSecret('test-encrypted-totp-secret');
        $user->setDecryptedTotpSecret('JBSWY3DPEHPK3PXP');
        $user->enableTwoFactor(
            new \DateTimeImmutable('2027-01-01 00:00:00'),
            [password_hash('BACKUPCODE1', \PASSWORD_BCRYPT, ['cost' => 4])],
        );

        return $user;
    }
}
