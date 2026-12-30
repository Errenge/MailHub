<?php

declare(strict_types=1);

namespace App\Service\Mail\Attachment;

final readonly class StoredAttachment
{
    public function __construct(
        public string $fileName,
        public string $mimeType,
        public int $size,
        public string $storagePath,
    ) {
    }
}
