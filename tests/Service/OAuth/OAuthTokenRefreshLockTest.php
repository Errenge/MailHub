<?php

declare(strict_types=1);

namespace App\Tests\Service\OAuth;

use App\Service\OAuth\OAuthTokenRefreshLock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\DoctrineDbalPostgreSqlStore;
use Symfony\Component\Uid\Uuid;

final class OAuthTokenRefreshLockTest extends KernelTestCase
{
    public function testLockPreventsParallelRefreshesAcrossConnectionsAndCanBeReacquiredAfterRelease(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $lockService = $this->createLockService($connection);
        $otherConnection = DriverManager::getConnection($connection->getParams());
        $otherLockService = $this->createLockService($otherConnection);
        $accountId = Uuid::v7()->toRfc4122();

        $first = $lockService->acquire($accountId, 0.0);
        self::assertNotNull($first);

        try {
            self::assertNull($lockService->acquire($accountId, 0.05));
            self::assertNull($this->createLockService($connection)->acquire($accountId, 0.0));
            self::assertNull($otherLockService->acquire($accountId, 0.0));
        } finally {
            $first->release();
        }

        try {
            $lockAfterReleaseService = $this->createLockService($otherConnection);
            $second = $lockAfterReleaseService->acquire($accountId, 0.0);
            self::assertNotNull($second);
            $second->release();
        } finally {
            $otherConnection->close();
        }
    }

    public function testInvalidAccountIdCannotBeLocked(): void
    {
        self::bootKernel();
        $lockService = $this->createLockService(self::getContainer()->get(Connection::class));

        self::assertNull($lockService->acquire('not-a-uuid', 0.0));
    }

    public function testDifferentUuidRepresentationsUseSameLock(): void
    {
        self::bootKernel();
        $lockService = $this->createLockService(self::getContainer()->get(Connection::class));
        $accountId = Uuid::v7()->toRfc4122();
        $first = $lockService->acquire($accountId, 0.0);
        self::assertNotNull($first);

        try {
            self::assertNull($lockService->acquire(strtoupper($accountId), 0.0));
        } finally {
            $first->release();
        }
    }

    public function testRejectsNonPositiveTtl(): void
    {
        self::bootKernel();
        $this->expectException(\InvalidArgumentException::class);
        new OAuthTokenRefreshLock(
            new LockFactory(new DoctrineDbalPostgreSqlStore(self::getContainer()->get(Connection::class))),
            0.0,
        );
    }

    private function createLockService(Connection $connection): OAuthTokenRefreshLock
    {
        return new OAuthTokenRefreshLock(new LockFactory(new DoctrineDbalPostgreSqlStore($connection)));
    }
}
