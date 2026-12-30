<?php

declare(strict_types=1);

namespace App\Service\Mail\Attachment;

final readonly class ValidatedAttachment
{
    public function __construct(
        public string $fileName,
        public string $mimeType,
        public int $size,
        public string $sourcePath,
    ) {
    }
}
