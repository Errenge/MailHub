<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Message;
use App\Repository\AttachmentRepository;
use App\Service\Attachment\AttachmentStorage;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MessageCleanupService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private AttachmentRepository $attachments,
        private AttachmentStorage $attachmentStorage,
    ) {
    }

    public function deleteMessage(Message $message): void
    {
        $storagePaths = $this->removeMessageRows($message);
        $this->entityManager->flush();

        foreach ($storagePaths as $storagePath) {
            $this->attachmentStorage->delete($storagePath);
        }
    }

    /**
     * Removes attachment rows and the message from the entity manager without flushing.
     * Returns attachment storage paths to delete after the transaction commits.
     *
     * @return list<string>
     */
    public function removeMessageRows(Message $message): array
    {
        $attachments = $this->attachments->findByMessage($message);
        $storagePaths = [];

        foreach ($attachments as $attachment) {
            $storagePath = $attachment->getStoragePath();

            if (null !== $storagePath) {
                $storagePaths[] = $storagePath;
            }

            $this->entityManager->remove($attachment);
        }

        $this->entityManager->remove($message);

        return $storagePaths;
    }

    /**
     * Evicts cached body content and attachment files/rows of one message.
     *
     * @return array{attachments: int, bytes: int}
     */
    public function clearBodyCache(Message $message): array
    {
        $attachments = $this->attachments->findByMessage($message);
        $storagePaths = [];
        $bytes = 0;

        foreach ($attachments as $attachment) {
            $storagePath = $attachment->getStoragePath();

            if (null === $storagePath) {
                continue;
            }

            $fullPath = $this->attachmentStorage->resolveExistingPath($storagePath);

            if (null !== $fullPath) {
                $bytes += (int) filesize($fullPath);
            }

            $storagePaths[] = $storagePath;
        }

        $count = \count($attachments);

        foreach ($attachments as $attachment) {
            $this->entityManager->remove($attachment);
        }

        $message->clearBodyContent();
        $this->entityManager->flush();

        foreach ($storagePaths as $storagePath) {
            $this->attachmentStorage->delete($storagePath);
        }

        return ['attachments' => $count, 'bytes' => $bytes];
    }
}
