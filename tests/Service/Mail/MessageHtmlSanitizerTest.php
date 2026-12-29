<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Service\Mail\MessageHtmlSanitizer;
use PHPUnit\Framework\TestCase;

final class MessageHtmlSanitizerTest extends TestCase
{
    public function testRemovesDangerousMarkupRemoteMediaAndUnsafeUrls(): void
    {
        $html = <<<'HTML'
<p onclick="alert(1)">Hallo <script>alert('xss')</script>
<img src="https://tracker.example/pixel.png" srcset="https://tracker.example/pixel@2x.png 2x" onerror="alert(2)">
<a href="javascript:alert(3)">Link</a>
<a href="https://example.com/page" rel="opener">Extern</a>
</p>
<style>body { background: url("https://evil.example/track.css"); }</style>
<iframe src="https://evil.example/frame"></iframe>
<object data="https://evil.example/object"></object>
<embed src="https://evil.example/embed">
<form action="https://evil.example/form"><input name="x" value="y"><button>Senden</button></form>
<div style="background-image: url(https://evil.example/bg.png)">Text</div>
<svg onload="alert(4)"><circle cx="1" cy="1" r="1"></circle></svg>
HTML;

        $sanitized = (new MessageHtmlSanitizer())->sanitize($html);

        self::assertNotNull($sanitized);
        self::assertStringContainsString('Hallo', $sanitized);
        self::assertStringContainsString('Link', $sanitized);
        self::assertStringContainsString('Text', $sanitized);
        self::assertStringContainsString('<a href="https://example.com/page" rel="noopener noreferrer nofollow" target="_blank">Extern</a>', $sanitized);
        self::assertStringNotContainsString('<script', $sanitized);
        self::assertStringNotContainsString('alert(', $sanitized);
        self::assertStringNotContainsString('onclick', $sanitized);
        self::assertStringNotContainsString('onerror', $sanitized);
        self::assertStringNotContainsString('onload', $sanitized);
        self::assertStringNotContainsString('<img', $sanitized);
        self::assertStringNotContainsString('tracker.example', $sanitized);
        self::assertStringNotContainsString('javascript:', $sanitized);
        self::assertStringNotContainsString('rel="opener"', $sanitized);
        self::assertStringNotContainsString('<style', $sanitized);
        self::assertStringNotContainsString('url(', $sanitized);
        self::assertStringNotContainsString('evil.example', $sanitized);
        self::assertStringNotContainsString('<iframe', $sanitized);
        self::assertStringNotContainsString('<object', $sanitized);
        self::assertStringNotContainsString('<embed', $sanitized);
        self::assertStringNotContainsString('<form', $sanitized);
        self::assertStringNotContainsString('<input', $sanitized);
        self::assertStringNotContainsString('<button', $sanitized);
        self::assertStringNotContainsString('<svg', $sanitized);
        self::assertStringNotContainsString('style=', $sanitized);
    }

    public function testKeepsSafeFormattingElementsAndAttributelessLinks(): void
    {
        $html = '<h2>Überschrift</h2><p><strong>Fett</strong> <em>kursiv</em></p><ul><li>Eins</li></ul><blockquote>Zitat</blockquote><table><tr><th scope="col">Spalte</th><td colspan="2">Wert</td></tr></table><a href="javascript:alert(1)">Ohne Link</a>';

        $sanitized = (new MessageHtmlSanitizer())->sanitize($html);

        self::assertNotNull($sanitized);
        self::assertStringContainsString('<h2>Überschrift</h2>', $sanitized);
        self::assertStringContainsString('<strong>Fett</strong>', $sanitized);
        self::assertStringContainsString('<ul><li>Eins</li></ul>', $sanitized);
        self::assertStringContainsString('<blockquote>Zitat</blockquote>', $sanitized);
        self::assertStringContainsString('<th scope="col">Spalte</th>', $sanitized);
        self::assertStringContainsString('<td colspan="2">Wert</td>', $sanitized);
        self::assertStringContainsString('>Ohne Link</a>', $sanitized);
        self::assertStringNotContainsString('javascript:', $sanitized);
    }

    public function testReturnsNullForEmptyOrMissingHtml(): void
    {
        $sanitizer = new MessageHtmlSanitizer();

        self::assertNull($sanitizer->sanitize(null));
        self::assertNull($sanitizer->sanitize('   '));
        self::assertNull($sanitizer->sanitize('<script>alert(1)</script>'));
    }
}
