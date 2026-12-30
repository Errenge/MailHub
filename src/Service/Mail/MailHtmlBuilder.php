<?php

declare(strict_types=1);

namespace App\Service\Mail;

/**
 * Builds a minimal, escaped HTML alternative from plain text and derives
 * plain text from sanitized HTML when needed.
 */
final readonly class MailHtmlBuilder
{
    public function fromPlainText(string $text): string
    {
        $escaped = htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
        $withBreaks = nl2br($escaped, false);

        return '<!DOCTYPE html><html lang="de"><head><meta charset="UTF-8"></head><body><div>'.$withBreaks.'</div></body></html>';
    }

    public function plainTextFromHtml(string $html): string
    {
        $withBreaks = preg_replace('~<br\s*/?>~i', "\n", $html) ?? $html;
        $withBreaks = preg_replace('~</p>~i', "\n\n", $withBreaks) ?? $withBreaks;
        $withBreaks = preg_replace('~</div>|</li>|</tr>~i', "\n", $withBreaks) ?? $withBreaks;
        $text = html_entity_decode(strip_tags($withBreaks), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);
        $text = preg_replace("/[ \t]+\n/u", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;

        return trim($text);
    }
}
