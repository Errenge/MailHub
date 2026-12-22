<?php

declare(strict_types=1);

namespace App\Service\Imap;

final readonly class RemoteFolderStatus
{
    public function __construct(
        public int $uidValidity,
        public ?int $uidNext = null,
        public ?int $highestModseq = null,
    ) {
    }
}
