<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Attachment;
use App\Entity\Message;
use App\Service\Attachment\AttachmentFilenameSanitizer;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Imap\Exception\ImapException;
use App\Service\Imap\Exception\ImapOperationException;
use App\Service\Imap\MailboxClientInterface;
use Doctrine\ORM\EntityManagerInterface;

final readonly class MessageContentLoader
{
    public function __construct(
        private MailboxClientInterface $mailboxClient,
        private EntityManagerInterface $entityManager,
        private AttachmentStorage $attachmentStorage,
        private AttachmentFilenameSanitizer $filenameSanitizer,
        private MessageHtmlSanitizer $htmlSanitizer,
    ) {
    }

    /**
     * Loads missing body content and attachments once from IMAP and stores them locally.
     *
     * @throws ImapException
     */
    public function load(Message $message): void
    {
        if (null !== $message->getBodyFetchedAt()) {
            return;
        }

        $session = $this->mailboxClient->openSession($message->getAccount());

        try {
            $remoteMessage = $session->fetchMessage($message->getFolder()->getName(), $message->getUid());
        } finally {
            $session->close();
        }

        $storedPaths = [];

        try {
            $attachments = [];

            foreach ($remoteMessage->attachments as $remoteAttachment) {
                $storagePath = $this->attachmentStorage->store($remoteAttachment->contents);
                $storedPaths[] = $storagePath;
                $attachment = new Attachment(
                    message: $message,
                    fileName: null === $remoteAttachment->fileName
                        ? null
                        : $this->filenameSanitizer->sanitize($remoteAttachment->fileName),
                    mimeType: $this->normalizeMimeType($remoteAttachment->mimeType),
                    size: \strlen($remoteAttachment->contents),
                    contentId: null === $remoteAttachment->contentId ? null : mb_substr($remoteAttachment->contentId, 0, 512),
                    inline: $remoteAttachment->inline,
                );
                $attachment->setStoragePath($storagePath);
                $attachments[] = $attachment;
            }

            $sanitizedHtml = $this->htmlSanitizer->sanitize($remoteMessage->html);
            $bodyText = $remoteMessage->text;

            if ((null === $bodyText || '' === trim($bodyText)) && null !== $sanitizedHtml) {
                $derived = html_entity_decode(strip_tags($sanitizedHtml), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
                $derived = preg_replace('/\s+/u', ' ', trim($derived)) ?? trim($derived);
                $bodyText = '' !== $derived ? $derived : null;
            }

            $message->setBodyContent($bodyText, $sanitizedHtml);
            $this->updateSnippet($message, $bodyText, $sanitizedHtml);

            foreach ($attachments as $attachment) {
                $this->entityManager->persist($attachment);
            }

            $this->entityManager->flush();
        } catch (\Throwable $exception) {
            foreach ($storedPaths as $storedPath) {
                $this->attachmentStorage->delete($storedPath);
            }

            if ($exception instanceof ImapException) {
                throw $exception;
            }

            throw new ImapOperationException('Could not store loaded message content.', 'MESSAGE_CONTENT_STORE_FAILED', $exception);
        }
    }

    private function normalizeMimeType(string $mimeType): string
    {
        $normalized = strtolower(trim($mimeType));

        if ('' === $normalized) {
            return 'application/octet-stream';
        }

        return mb_substr($normalized, 0, 255);
    }

    private function updateSnippet(Message $message, ?string $text, ?string $html): void
    {
        $existing = $message->getSnippet();

        if (null !== $existing && '' !== trim($existing)) {
            return;
        }

        $source = $text;

        if (null === $source || '' === trim($source)) {
            $source = null === $html ? null : html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        }

        if (null === $source) {
            return;
        }

        $normalized = preg_replace('/\s+/u', ' ', trim($source)) ?? trim($source);

        if ('' === $normalized) {
            return;
        }

        $message->setSnippet(mb_substr($normalized, 0, 200));
    }
}
