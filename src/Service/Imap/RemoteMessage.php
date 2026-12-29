<?php

declare(strict_types=1);

namespace App\Service\Imap;

final readonly class RemoteMessage
{
    /**
     * @param list<RemoteAttachment> $attachments
     */
    public function __construct(
        public ?string $text,
        public ?string $html,
        public array $attachments,
    ) {
    }
}
