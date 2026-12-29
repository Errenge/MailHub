<?php

declare(strict_types=1);

namespace App\Service\Mail;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Sanitizes email HTML with an explicit allowlist. Remote media, scripts,
 * styles, forms, event handlers and unsafe URLs are removed.
 */
final readonly class MessageHtmlSanitizer
{
    private HtmlSanitizer $sanitizer;

    public function __construct()
    {
        $this->sanitizer = new HtmlSanitizer($this->buildConfig());
    }

    public function sanitize(?string $html): ?string
    {
        if (null === $html || '' === trim($html)) {
            return null;
        }

        try {
            $sanitized = $this->sanitizer->sanitize($html);
        } catch (\Throwable) {
            return null;
        }

        return '' === trim($sanitized) ? null : $sanitized;
    }

    private function buildConfig(): HtmlSanitizerConfig
    {
        $config = (new HtmlSanitizerConfig())
            ->defaultAction(HtmlSanitizerAction::Block)
            ->withMaxInputLength(2_000_000)
            ->allowLinkSchemes(['http', 'https', 'mailto'])
            ->allowRelativeLinks(false)
            ->forceAttribute('a', 'rel', 'noopener noreferrer nofollow')
            ->forceAttribute('a', 'target', '_blank');

        $allowedElements = [
            'p' => ['dir', 'lang'],
            'br' => [],
            'div' => ['dir', 'lang'],
            'span' => ['dir', 'lang'],
            'strong' => [],
            'b' => [],
            'em' => [],
            'i' => [],
            'u' => [],
            's' => [],
            'del' => [],
            'ins' => [],
            'blockquote' => ['dir', 'lang'],
            'pre' => [],
            'code' => [],
            'ul' => [],
            'ol' => ['start'],
            'li' => [],
            'h1' => [],
            'h2' => [],
            'h3' => [],
            'h4' => [],
            'h5' => [],
            'h6' => [],
            'table' => [],
            'thead' => [],
            'tbody' => [],
            'tfoot' => [],
            'tr' => [],
            'th' => ['colspan', 'rowspan', 'scope'],
            'td' => ['colspan', 'rowspan'],
            'caption' => [],
            'colgroup' => [],
            'col' => ['span'],
            'a' => ['href', 'title'],
            'hr' => [],
            'dl' => [],
            'dt' => [],
            'dd' => [],
        ];

        foreach ($allowedElements as $element => $attributes) {
            $config = $config->allowElement($element, $attributes);
        }

        foreach ([
            'script',
            'style',
            'iframe',
            'object',
            'embed',
            'form',
            'input',
            'button',
            'textarea',
            'select',
            'option',
            'svg',
            'math',
            'img',
            'picture',
            'source',
            'video',
            'audio',
            'link',
            'meta',
            'base',
            'frame',
            'frameset',
            'applet',
            'portal',
        ] as $droppedElement) {
            $config = $config->dropElement($droppedElement);
        }

        return $config;
    }
}
