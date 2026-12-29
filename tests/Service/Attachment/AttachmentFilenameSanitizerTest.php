<?php

declare(strict_types=1);

namespace App\Tests\Service\Attachment;

use App\Service\Attachment\AttachmentFilenameSanitizer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\HeaderUtils;

final class AttachmentFilenameSanitizerTest extends TestCase
{
    public function testSanitizesHeaderInjectionPathTraversalAndQuotes(): void
    {
        $sanitizer = new AttachmentFilenameSanitizer();

        self::assertSame('evilX-Injected: 1.html', $sanitizer->sanitize("evil\r\nX-Injected: 1\".html"));
        self::assertSame('passwd', $sanitizer->sanitize('../../etc/passwd'));
        self::assertSame('anhang', $sanitizer->sanitize(''));
        self::assertSame('anhang', $sanitizer->sanitize(null));
        self::assertStringNotContainsString('/', $sanitizer->sanitize('a/b\\c.txt'));
        self::assertStringNotContainsString("\r", $sanitizer->sanitize("a\r\nb.txt"));
        self::assertStringNotContainsString("\n", $sanitizer->sanitize("a\r\nb.txt"));
    }

    public function testBuildsSafeContentDispositionForUnicodeFilenames(): void
    {
        $sanitizer = new AttachmentFilenameSanitizer();
        $filename = $sanitizer->sanitize('Prüfbericht "Q4".pdf');
        $fallback = $sanitizer->asciiFallback($filename);

        self::assertSame('Prüfbericht Q4.pdf', $filename);
        self::assertSame('Prufbericht Q4.pdf', $fallback);

        $disposition = HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, $fallback);

        self::assertStringStartsWith('attachment;', $disposition);
        self::assertStringContainsString('filename="Prufbericht Q4.pdf"', $disposition);
        self::assertStringContainsString("filename*=utf-8''", $disposition);
        self::assertStringNotContainsString("\r", $disposition);
        self::assertStringNotContainsString("\n", $disposition);
    }

    public function testAsciiFallbackUsesSafeExtensionOrDefault(): void
    {
        $sanitizer = new AttachmentFilenameSanitizer();

        self::assertSame('anhang.pdf', $sanitizer->asciiFallback('日本語.pdf'));
        self::assertSame('anhang', $sanitizer->asciiFallback('日本語'));
    }
}
