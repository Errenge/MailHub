<?php

declare(strict_types=1);

namespace App\Service\Mail\Attachment;

final readonly class MailAttachmentInput
{
    public function __construct(
        public string $sourcePath,
        public string $fileName,
    ) {
    }
}
