<?php

declare(strict_types=1);

namespace App\Service\Mail;

final readonly class MailSendResult
{
    public function __construct(
        public string $messageId,
        public ?string $sentFolderPath,
        public ?string $appendErrorCode,
        public int $sizeBytes,
    ) {
    }

    public function wasSavedToSent(): bool
    {
        return null === $this->appendErrorCode;
    }
}
