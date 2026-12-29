<?php

declare(strict_types=1);

namespace App\Service\Attachment;

use App\Repository\AttachmentRepository;
use App\Repository\MessageRepository;
use App\Service\Mail\MessageCleanupService;

final readonly class AttachmentCacheCleaner
{
    public function __construct(
        private MessageRepository $messages,
        private AttachmentRepository $attachments,
        private AttachmentStorage $attachmentStorage,
        private MessageCleanupService $messageCleanup,
        private int $maxBytes,
        private int $retentionDays,
    ) {
    }

    public function cleanup(): CacheCleanupResult
    {
        $orphanFilesDeleted = 0;
        $messagesEvicted = 0;
        $attachmentsRemoved = 0;
        $bytesFreed = 0;

        $referencedPaths = [];

        foreach ($this->attachments->findAllStoragePaths() as $storagePath) {
            $referencedPaths[$this->normalizePath($storagePath)] = true;
        }

        foreach ($this->attachmentStorage->listStoredFiles() as $relativePath) {
            if (isset($referencedPaths[$this->normalizePath($relativePath)])) {
                continue;
            }

            $fullPath = $this->attachmentStorage->resolveExistingPath($relativePath);
            $bytesFreed += null === $fullPath ? 0 : (int) filesize($fullPath);
            $this->attachmentStorage->delete($relativePath);
            ++$orphanFilesDeleted;
        }

        if ($this->retentionDays > 0) {
            $cutoff = (new \DateTimeImmutable())->modify(\sprintf('-%d days', $this->retentionDays));

            foreach ($this->messages->findWithBodyFetchedBefore($cutoff) as $message) {
                $removed = $this->messageCleanup->clearBodyCache($message);
                ++$messagesEvicted;
                $attachmentsRemoved += $removed['attachments'];
                $bytesFreed += $removed['bytes'];
            }
        }

        if ($this->maxBytes > 0) {
            $totalBytes = $this->totalAttachmentBytes();

            foreach ($this->messages->findWithCachedBodyOrderedByOldestFetch() as $message) {
                if ($totalBytes <= $this->maxBytes) {
                    break;
                }

                if ([] === $this->attachments->findByMessage($message)) {
                    continue;
                }

                $removed = $this->messageCleanup->clearBodyCache($message);
                ++$messagesEvicted;
                $attachmentsRemoved += $removed['attachments'];
                $bytesFreed += $removed['bytes'];
                $totalBytes = max(0, $totalBytes - $removed['bytes']);
            }
        }

        return new CacheCleanupResult(
            orphanFilesDeleted: $orphanFilesDeleted,
            messagesEvicted: $messagesEvicted,
            attachmentsRemoved: $attachmentsRemoved,
            bytesFreed: $bytesFreed,
        );
    }

    private function totalAttachmentBytes(): int
    {
        $bytes = 0;

        foreach ($this->attachments->findAllStoragePaths() as $storagePath) {
            $fullPath = $this->attachmentStorage->resolveExistingPath($storagePath);

            if (null !== $fullPath) {
                $bytes += (int) filesize($fullPath);
            }
        }

        return $bytes;
    }

    private function normalizePath(string $path): string
    {
        return ltrim(str_replace('\\', '/', $path), '/');
    }
}
