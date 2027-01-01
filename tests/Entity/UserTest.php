<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\UuidV7;

final class UserTest extends TestCase
{
    public function testDefaultsRolesAndIdentifier(): void
    {
        $createdAt = new \DateTimeImmutable('2026-12-22 12:00:00');
        $user = new User(' Admin@Example.COM ', 'hashed-password', createdAt: $createdAt);

        self::assertInstanceOf(UuidV7::class, $user->getId());
        self::assertSame('admin@example.com', $user->getEmail());
        self::assertSame('admin@example.com', $user->getUserIdentifier());
        self::assertSame('hashed-password', $user->getPassword());
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $user->getRoles());
        self::assertTrue($user->isActive());
        self::assertSame($createdAt, $user->getCreatedAt());
        self::assertSame($createdAt, $user->getUpdatedAt());
        self::assertSame('admin@example.com', (string) $user);
    }

    public function testRolesAlwaysIncludeUserRoleAndRejectInvalidNames(): void
    {
        $user = new User('admin@example.com', 'hash', roles: ['ROLE_CUSTOM']);
        self::assertSame(['ROLE_CUSTOM', 'ROLE_USER'], $user->getRoles());

        $user->setRoles(['ROLE_ADMIN']);
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $user->getRoles());

        $this->expectException(\InvalidArgumentException::class);
        $user->setRoles(['admin']);
    }

    public function testPasswordCanBeSetAfterConstruction(): void
    {
        $user = new User('admin@example.com');

        self::assertNull($user->getPassword());
        $user->setPasswordHash('hashed-password');
        self::assertSame('hashed-password', $user->getPassword());
    }

    public function testSetPasswordHashRejectsEmptyHash(): void
    {
        $user = new User('admin@example.com', 'hash');

        $this->expectException(\InvalidArgumentException::class);
        $user->setPasswordHash('');
    }

    public function testSetPasswordHashRejectsOverlongHash(): void
    {
        $user = new User('admin@example.com', 'hash');

        $this->expectException(\InvalidArgumentException::class);
        $user->setPasswordHash(str_repeat('x', 256));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideInvalidEmails(): iterable
    {
        yield 'invalid' => ['not-an-email'];
        yield 'empty' => ['   '];
        yield 'too long' => [str_repeat('a', 315).'@example.com'];
    }

    #[DataProvider('provideInvalidEmails')]
    public function testRejectsInvalidEmail(string $email): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new User($email, 'hash');
    }

    public function testDebugInfoDoesNotExposePasswordHash(): void
    {
        $user = new User('admin@example.com', 'super-secret-hash');

        ob_start();
        var_dump($user);
        $dump = (string) ob_get_clean();

        self::assertStringNotContainsString('super-secret-hash', $dump);
        self::assertStringContainsString('admin@example.com', $dump);
    }

    public function testCanBeDeactivated(): void
    {
        $user = new User('admin@example.com', 'hash');
        $user->setActive(false);

        self::assertFalse($user->isActive());
    }

    public function testTwoFactorIsDisabledByDefault(): void
    {
        $user = new User('admin@example.com', 'hash');

        self::assertFalse($user->isTwoFactorEnabled());
        self::assertFalse($user->isTotpAuthenticationEnabled());
        self::assertNull($user->getTotpAuthenticationConfiguration());
        self::assertNull($user->getEncryptedTotpSecret());
        self::assertNull($user->getTwoFactorEnabledAt());
        self::assertFalse($user->hasBackupCodes());
        self::assertSame([], $user->getBackupCodeHashes());
    }

    public function testTwoFactorRequiresSecretAndEnabledTimestamp(): void
    {
        $user = new User('admin@example.com', 'hash');
        $user->setEncryptedTotpSecret('encrypted-secret');
        $user->setDecryptedTotpSecret('JBSWY3DPEHPK3PXP');

        // A prepared but unconfirmed secret must not count as enabled.
        self::assertFalse($user->isTotpAuthenticationEnabled());

        $enabledAt = new \DateTimeImmutable('2027-01-01 10:00:00');
        $user->enableTwoFactor($enabledAt, [password_hash('BACKUPCODE1', \PASSWORD_BCRYPT, ['cost' => 4])]);

        self::assertTrue($user->isTwoFactorEnabled());
        self::assertSame($enabledAt, $user->getTwoFactorEnabledAt());
        self::assertSame('admin@example.com', $user->getTotpAuthenticationUsername());

        $configuration = $user->getTotpAuthenticationConfiguration();
        self::assertNotNull($configuration);
        self::assertSame('JBSWY3DPEHPK3PXP', $configuration->getSecret());
        self::assertSame('sha1', $configuration->getAlgorithm());
        self::assertSame(30, $configuration->getPeriod());
        self::assertSame(6, $configuration->getDigits());
    }

    public function testBackupCodesAreNormalizedAndSingleUse(): void
    {
        $hash1 = password_hash('BACKUPCODE1', \PASSWORD_BCRYPT, ['cost' => 4]);
        $hash2 = password_hash('BACKUPCODE2', \PASSWORD_BCRYPT, ['cost' => 4]);
        $user = new User('admin@example.com', 'hash');
        $user->enableTwoFactor(new \DateTimeImmutable(), [$hash1, $hash2]);

        self::assertTrue($user->isBackupCode('backup-code-1'));
        self::assertTrue($user->isBackupCode(' BackUpCode2 '));
        self::assertFalse($user->isBackupCode('wrong-code'));
        self::assertFalse($user->isBackupCode(''));

        $user->invalidateBackupCode('BACKUP-CODE-1');

        self::assertFalse($user->isBackupCode('BACKUPCODE1'));
        self::assertTrue($user->isBackupCode('BACKUPCODE2'));
        self::assertCount(1, $user->getBackupCodeHashes());
        self::assertSame(['BACKUPCODE1', 'BACKUPCODE2', 'ABCDEF'], [
            User::normalizeBackupCode('BACKUPCODE1'),
            User::normalizeBackupCode('backup-code-2'),
            User::normalizeBackupCode('AB CD-EF'),
        ]);
    }

    public function testResetTwoFactorClearsSecretAndBackupCodes(): void
    {
        $user = new User('admin@example.com', 'hash');
        $user->setEncryptedTotpSecret('encrypted-secret');
        $user->setDecryptedTotpSecret('JBSWY3DPEHPK3PXP');
        $user->enableTwoFactor(new \DateTimeImmutable(), [password_hash('BACKUPCODE1', \PASSWORD_BCRYPT, ['cost' => 4])]);

        $user->resetTwoFactor();

        self::assertFalse($user->isTwoFactorEnabled());
        self::assertNull($user->getEncryptedTotpSecret());
        self::assertNull($user->getDecryptedTotpSecret());
        self::assertNull($user->getTwoFactorEnabledAt());
        self::assertFalse($user->hasBackupCodes());
    }

    public function testDebugInfoDoesNotExposeTwoFactorSecrets(): void
    {
        $user = new User('admin@example.com', 'super-secret-hash');
        $user->setEncryptedTotpSecret('encrypted-totp-secret');
        $user->setDecryptedTotpSecret('plain-totp-secret');
        $user->enableTwoFactor(new \DateTimeImmutable(), [password_hash('BACKUPCODE1', \PASSWORD_BCRYPT, ['cost' => 4])]);

        ob_start();
        var_dump($user);
        $dump = (string) ob_get_clean();

        self::assertStringNotContainsString('super-secret-hash', $dump);
        self::assertStringNotContainsString('encrypted-totp-secret', $dump);
        self::assertStringNotContainsString('plain-totp-secret', $dump);
        self::assertStringNotContainsString('BACKUPCODE1', $dump);
        self::assertStringContainsString('admin@example.com', $dump);
        self::assertStringContainsString('twoFactorEnabled', $dump);
    }

    public function testSerializationExcludesPlaintextTotpSecretAndBackupCodeHashes(): void
    {
        $backupHash = password_hash('BACKUPCODE1', \PASSWORD_BCRYPT, ['cost' => 4]);
        $user = new User('admin@example.com', 'hash');
        $user->setEncryptedTotpSecret('encrypted-totp-secret');
        $user->setDecryptedTotpSecret('plain-totp-secret');
        $user->enableTwoFactor(new \DateTimeImmutable('2027-01-01 10:00:00'), [$backupHash]);

        $serialized = serialize($user);

        self::assertStringNotContainsString('plain-totp-secret', $serialized);
        self::assertStringNotContainsString('BACKUPCODE1', $serialized);
        self::assertStringNotContainsString($backupHash, $serialized);

        $restored = unserialize($serialized, ['allowed_classes' => true]);
        self::assertInstanceOf(User::class, $restored);
        self::assertNull($restored->getDecryptedTotpSecret());
        self::assertSame([], $restored->getBackupCodeHashes());
        self::assertTrue($restored->isTwoFactorEnabled());
    }

    public function testUnserializationAcceptsLegacySessionPayload(): void
    {
        $user = new User('admin@example.com', 'hash');
        $legacyProperties = get_mangled_object_vars($user);
        unset(
            $legacyProperties["\0App\Entity\User\0encryptedTotpSecret"],
            $legacyProperties["\0App\Entity\User\0twoFactorEnabledAt"],
            $legacyProperties["\0App\Entity\User\0backupCodes"],
            $legacyProperties["\0App\Entity\User\0totpSecret"],
        );
        $legacyArray = serialize($legacyProperties);
        $count = 0;
        $legacyPayload = preg_replace('/^a:(\d+):\{/', 'O:15:"App\Entity\User":$1:{', $legacyArray, 1, $count);
        self::assertIsString($legacyPayload);
        self::assertSame(1, $count);

        $restored = unserialize($legacyPayload, ['allowed_classes' => true]);

        self::assertInstanceOf(User::class, $restored);
        self::assertSame('admin@example.com', $restored->getEmail());
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $restored->getRoles());
        self::assertSame('hash', $restored->getPassword());
        self::assertFalse($restored->isTwoFactorEnabled());
        self::assertNull($restored->getDecryptedTotpSecret());
    }

    public function testIsEqualToComparesSecurityRelevantState(): void
    {
        $user = new User('admin@example.com', 'hash');
        self::assertTrue($user->isEqualTo(clone $user));

        $otherEmail = clone $user;
        (new \ReflectionProperty(User::class, 'email'))->setValue($otherEmail, 'other@example.com');
        self::assertFalse($user->isEqualTo($otherEmail));

        $otherPassword = clone $user;
        (new \ReflectionProperty(User::class, 'password'))->setValue($otherPassword, 'other-hash');
        self::assertFalse($user->isEqualTo($otherPassword));

        $inactive = clone $user;
        $inactive->setActive(false);
        self::assertFalse($user->isEqualTo($inactive));

        $withTwoFactor = clone $user;
        $withTwoFactor->enableTwoFactor(new \DateTimeImmutable('2027-01-01 10:00:00'), []);
        self::assertFalse($user->isEqualTo($withTwoFactor));
        self::assertTrue($withTwoFactor->isEqualTo(clone $withTwoFactor));
    }
}
