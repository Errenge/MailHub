<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Service\Mail\Attachment\MailAttachmentInput;

final readonly class MailDraft
{
    /**
     * @param list<string>              $to
     * @param list<string>              $cc
     * @param list<string>              $bcc
     * @param list<string>              $replyTo
     * @param list<string>              $references
     * @param list<MailAttachmentInput> $attachments
     */
    public function __construct(
        public array $to,
        public array $cc = [],
        public array $bcc = [],
        public string $subject = '',
        public string $text = '',
        public ?string $html = null,
        public array $replyTo = [],
        public ?string $inReplyTo = null,
        public array $references = [],
        public array $attachments = [],
    ) {
    }
}
