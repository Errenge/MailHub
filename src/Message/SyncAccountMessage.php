<?php

declare(strict_types=1);

namespace App\Message;

use Symfony\Component\Uid\Uuid;

/**
 * Queue payload intentionally contains only the account ID (no secrets or mail content).
 */
final readonly class SyncAccountMessage
{
    public string $accountId;

    public function __construct(string $accountId)
    {
        try {
            $uuid = Uuid::fromString($accountId);
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException('Account ID must be a valid UUID.');
        }

        $this->accountId = $uuid->toRfc4122();
    }
}
