<?php

declare(strict_types=1);

namespace App\Service\Search;

final readonly class SearchHighlighter
{
    public const string START_MARKER = '[[[H]]]';
    public const string END_MARKER = '[[[/H]]]';

    public function headlineOptions(): string
    {
        return \sprintf(
            'StartSel=%s, StopSel=%s, MaxWords=35, MinWords=10, ShortWord=2, HighlightAll=false',
            self::START_MARKER,
            self::END_MARKER,
        );
    }

    /**
     * Escapes ts_headline output first and only then inserts safe <mark> tags.
     */
    public function highlight(?string $text): string
    {
        if (null === $text || '' === $text) {
            return '';
        }

        $escaped = htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');

        return str_replace(
            [self::START_MARKER, self::END_MARKER],
            ['<mark class="rounded bg-amber-200 px-0.5 font-semibold text-slate-900">', '</mark>'],
            $escaped,
        );
    }
}
