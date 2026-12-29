<?php

declare(strict_types=1);

namespace App\Service\Attachment;

final readonly class CacheCleanupResult
{
    public function __construct(
        public int $orphanFilesDeleted,
        public int $messagesEvicted,
        public int $attachmentsRemoved,
        public int $bytesFreed,
    ) {
    }
}
