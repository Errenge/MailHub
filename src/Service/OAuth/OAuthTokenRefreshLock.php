<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Cross-process per-account refresh lock backed by PostgreSQL advisory locks
 * (shared between web, worker, and scheduler processes).
 */
final readonly class OAuthTokenRefreshLock
{
    private const POLL_MICROSECONDS = 100_000;

    public function __construct(
        private LockFactory $lockFactory,
        private float $ttlSeconds = 60.0,
    ) {
        if ($ttlSeconds <= 0) {
            throw new \InvalidArgumentException('Lock TTL must be positive.');
        }
    }

    /**
     * Acquires the adaptive lock, waiting up to $waitSeconds for a competing
     * refresh to finish.
     */
    public function acquire(string $accountId, float $waitSeconds = 5.0): ?LockInterface
    {
        try {
            $uuid = Uuid::fromString($accountId);
        } catch (\InvalidArgumentException) {
            return null;
        }

        $lock = $this->lockFactory->createLock('mailhub-oauth-refresh-'.$uuid->toRfc4122(), $this->ttlSeconds);
        $deadline = microtime(true) + max(0.0, $waitSeconds);

        while (true) {
            if ($lock->acquire(false)) {
                return $lock;
            }

            if (microtime(true) >= $deadline) {
                return null;
            }

            usleep(self::POLL_MICROSECONDS);
        }
    }
}
