<?php

declare(strict_types=1);

namespace App\Service\Imap;

final readonly class RemoteAttachment
{
    public function __construct(
        public ?string $fileName,
        public string $mimeType,
        public ?string $contentId,
        public bool $inline,
        public string $contents,
    ) {
    }
}
