<?php

declare(strict_types=1);

namespace App\Service\Sync;

use App\Entity\Account;

final readonly class AccountSyncRunner
{
    public function __construct(
        private SyncService $syncService,
        private AccountSyncLock $lock,
    ) {
    }

    /**
     * Acquires the per-account lock and runs the sync.
     *
     * @return bool false when another sync is already running for this account
     */
    public function run(Account $account): bool
    {
        $lock = $this->lock->acquire($account->getId()->toRfc4122());

        if (null === $lock) {
            return false;
        }

        try {
            $this->syncService->syncAccount($account);

            return true;
        } finally {
            $lock->release();
        }
    }
}
