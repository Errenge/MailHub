<?php

declare(strict_types=1);

namespace App\Tests\Service\Search;

use App\Service\Search\SearchHighlighter;
use PHPUnit\Framework\TestCase;

final class SearchHighlighterTest extends TestCase
{
    public function testEscapesHtmlBeforeInsertingMarkers(): void
    {
        $highlighter = new SearchHighlighter();
        $headline = SearchHighlighter::START_MARKER.'<script>alert("x")</script> & <b>Text</b>'.SearchHighlighter::END_MARKER;

        $highlighted = $highlighter->highlight($headline);

        self::assertStringNotContainsString('<script>', $highlighted);
        self::assertStringNotContainsString('<b>', $highlighted);
        self::assertStringContainsString('&lt;script&gt;', $highlighted);
        self::assertStringContainsString('&amp;', $highlighted);
        self::assertStringContainsString('<mark class="rounded bg-amber-200 px-0.5 font-semibold text-slate-900">', $highlighted);
        self::assertStringEndsWith('</mark>', $highlighted);
    }

    public function testReturnsEmptyStringForEmptyInput(): void
    {
        $highlighter = new SearchHighlighter();

        self::assertSame('', $highlighter->highlight(null));
        self::assertSame('', $highlighter->highlight(''));
    }

    public function testOptionsContainSafeMarkers(): void
    {
        $options = (new SearchHighlighter())->headlineOptions();

        self::assertStringContainsString('StartSel='.SearchHighlighter::START_MARKER, $options);
        self::assertStringContainsString('StopSel='.SearchHighlighter::END_MARKER, $options);
    }
}
