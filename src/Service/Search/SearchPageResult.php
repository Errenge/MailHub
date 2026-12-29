<?php

declare(strict_types=1);

namespace App\Service\Search;

final readonly class SearchPageResult
{
    /**
     * @param list<SearchResultItem> $items
     */
    public function __construct(
        public array $items,
        public int $total,
        public int $page,
        public int $totalPages,
    ) {
    }
}
