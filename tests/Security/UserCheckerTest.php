<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\User;
use App\Security\UserChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\DisabledException;

final class UserCheckerTest extends TestCase
{
    public function testActiveUserPasses(): void
    {
        $checker = new UserChecker();
        $user = new User('admin@example.com', 'hash', active: true);

        $checker->checkPreAuth($user);
        $checker->checkPostAuth($user);

        self::assertTrue($user->isActive());
    }

    public function testInactiveUserIsRejected(): void
    {
        $checker = new UserChecker();
        $user = new User('admin@example.com', 'hash', active: false);

        $this->expectException(DisabledException::class);
        $checker->checkPreAuth($user);
    }
}
