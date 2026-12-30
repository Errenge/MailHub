<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Service\Mail\MailHtmlBuilder;
use PHPUnit\Framework\TestCase;

final class MailHtmlBuilderTest extends TestCase
{
    public function testFromPlainTextEscapesMarkupAndKeepsLineBreaks(): void
    {
        $html = (new MailHtmlBuilder())->fromPlainText("Hallo <script>alert(1)</script>\nZeile 2");

        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('<br>', $html);
        self::assertStringContainsString('Zeile 2', $html);
        self::assertStringContainsString('<meta charset="UTF-8">', $html);
    }

    public function testPlainTextFromHtmlBuildsReadableText(): void
    {
        $builder = new MailHtmlBuilder();

        self::assertSame("Hallo Welt\n\nZeile 2", $builder->plainTextFromHtml('<p>Hallo <strong>Welt</strong></p><p>Zeile 2</p>'));
    }
}
