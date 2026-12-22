<?php

declare(strict_types=1);

namespace App\Tests\Service\Sync;

use App\Service\Sync\AccountSyncLock;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Lock\Store\DoctrineDbalPostgreSqlStore;
use Symfony\Component\Uid\Uuid;

final class AccountSyncLockTest extends KernelTestCase
{
    public function testLockPreventsParallelRunsAndCanBeReacquiredAfterRelease(): void
    {
        self::bootKernel();
        $lockService = self::getContainer()->get(AccountSyncLock::class);
        $accountId = Uuid::v7()->toRfc4122();

        $first = $this->tryAcquire($lockService, $accountId);
        self::assertNotNull($first);

        try {
            self::assertNull($lockService->acquire($accountId));
        } finally {
            $first->release();
        }

        $connection = self::getContainer()->get(Connection::class);
        $freshLockService = new AccountSyncLock(new LockFactory(new DoctrineDbalPostgreSqlStore($connection)));
        $second = $freshLockService->acquire($accountId);
        self::assertNotNull($second);
        $second->release();
    }

    public function testInvalidAccountIdCannotBeLocked(): void
    {
        self::bootKernel();
        $lockService = self::getContainer()->get(AccountSyncLock::class);

        self::assertNull($lockService->acquire('not-a-uuid'));
    }

    public function testDifferentUuidRepresentationsUseSameLock(): void
    {
        self::bootKernel();
        $lockService = self::getContainer()->get(AccountSyncLock::class);
        $accountId = Uuid::v7()->toRfc4122();
        $upperCaseId = strtoupper($accountId);
        $first = $this->tryAcquire($lockService, $accountId);
        self::assertNotNull($first);

        try {
            self::assertNull($this->tryAcquire($lockService, $upperCaseId));
        } finally {
            $first->release();
        }
    }

    private function tryAcquire(AccountSyncLock $lockService, string $accountId): ?LockInterface
    {
        return $lockService->acquire($accountId);
    }
}
