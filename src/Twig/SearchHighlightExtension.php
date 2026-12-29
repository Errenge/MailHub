<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\Search\SearchHighlighter;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class SearchHighlightExtension extends AbstractExtension
{
    public function __construct(
        private readonly SearchHighlighter $highlighter,
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('search_highlight', $this->highlighter->highlight(...), ['is_safe' => ['html']]),
        ];
    }
}
