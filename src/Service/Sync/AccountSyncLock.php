<?php

declare(strict_types=1);

namespace App\Service\Sync;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Uid\Uuid;

final readonly class AccountSyncLock
{
    public function __construct(
        private LockFactory $lockFactory,
    ) {
    }

    public function acquire(string $accountId): ?LockInterface
    {
        try {
            $uuid = Uuid::fromString($accountId);
        } catch (\InvalidArgumentException) {
            return null;
        }

        $lock = $this->lockFactory->createLock('mailhub-sync-account-'.$uuid->toRfc4122(), 900.0);

        if (!$lock->acquire(false)) {
            return null;
        }

        return $lock;
    }
}
