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
}
