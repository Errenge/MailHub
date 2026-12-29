<?php

declare(strict_types=1);

namespace App\Service\Search;

use App\Entity\Message;

final readonly class SearchResultItem
{
    public function __construct(
        public Message $message,
        public float $rank,
        public string $headline,
    ) {
    }
}
