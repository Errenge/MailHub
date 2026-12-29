<?php

declare(strict_types=1);

namespace App\Dev;

final readonly class DemoSeedResult
{
    public function __construct(
        public int $accounts,
        public int $folders,
        public int $messages,
        public int $attachments,
    ) {
    }
}
