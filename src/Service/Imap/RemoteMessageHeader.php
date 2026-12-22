<?php

declare(strict_types=1);

namespace App\Service\Imap;

final readonly class RemoteMessageHeader
{
    /**
     * @param list<RemoteAddress> $fromAddresses
     * @param list<RemoteAddress> $toAddresses
     * @param list<RemoteAddress> $ccAddresses
     * @param list<RemoteAddress> $replyToAddresses
     * @param list<string>        $references
     * @param list<string>        $flags
     */
    public function __construct(
        public int $uid,
        public ?string $messageId,
        public ?string $subject,
        public array $fromAddresses,
        public array $toAddresses,
        public array $ccAddresses,
        public array $replyToAddresses,
        public ?string $inReplyTo,
        public array $references,
        public ?\DateTimeImmutable $date,
        public ?int $size,
        public array $flags,
        public bool $hasAttachments,
    ) {
    }

    public function isRead(): bool
    {
        return $this->hasFlag('\Seen');
    }

    public function isFlagged(): bool
    {
        return $this->hasFlag('\Flagged');
    }

    private function hasFlag(string $flag): bool
    {
        return \in_array(strtolower($flag), array_map(static fn (string $item): string => strtolower($item), $this->flags), true);
    }
}
