<?php

declare(strict_types=1);

namespace App\Service\Mail\Attachment;

use App\Service\Attachment\AttachmentFilenameSanitizer;
use App\Service\Mail\Exception\MailSendException;

/**
 * Validates outgoing attachments by filename extension and detected MIME type.
 * Only explicitly allowlisted pairs are accepted; SVG, HTML and scripts are
 * rejected by construction.
 */
final readonly class MailAttachmentValidator
{
    /**
     * @var array<string, list<string>>
     */
    private const array ALLOWED_TYPES = [
        'pdf' => ['application/pdf'],
        'txt' => ['text/plain'],
        'csv' => ['text/csv', 'text/plain', 'application/csv'],
        'md' => ['text/markdown', 'text/plain'],
        'ics' => ['text/calendar', 'text/plain'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'doc' => ['application/msword'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xls' => ['application/vnd.ms-excel'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'ppt' => ['application/vnd.ms-powerpoint'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        'odt' => ['application/vnd.oasis.opendocument.text'],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet'],
        'odp' => ['application/vnd.oasis.opendocument.presentation'],
        'zip' => ['application/zip'],
    ];

    /**
     * @var array<string, string>
     */
    private const array ZIP_CONTAINER_PARTS = [
        'docx' => 'word/document.xml',
        'xlsx' => 'xl/workbook.xml',
        'pptx' => 'ppt/presentation.xml',
    ];

    /**
     * @var array<string, string>
     */
    private const array ODF_MIMETYPES = [
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'odp' => 'application/vnd.oasis.opendocument.presentation',
    ];

    public function __construct(
        private AttachmentFilenameSanitizer $filenameSanitizer,
        private int $maxAttachmentBytes,
        private int $maxTotalBytes,
    ) {
        if ($maxAttachmentBytes < 1 || $maxTotalBytes < $maxAttachmentBytes) {
            throw new \InvalidArgumentException('Invalid attachment size limits.');
        }
    }

    public function validateFile(string $sourcePath, string $originalFileName): ValidatedAttachment
    {
        $fileName = $this->filenameSanitizer->sanitize($originalFileName, '');

        if ('' === $fileName) {
            throw new MailSendException('Attachment filename is invalid.', 'MAIL_ATTACHMENT_INVALID_NAME');
        }

        if (!is_file($sourcePath) || !is_readable($sourcePath) || is_link($sourcePath)) {
            throw new MailSendException('Attachment file is not readable.', 'MAIL_ATTACHMENT_NOT_READABLE');
        }

        $size = filesize($sourcePath);

        if (false === $size) {
            throw new MailSendException('Attachment file is not readable.', 'MAIL_ATTACHMENT_NOT_READABLE');
        }

        if (0 === $size) {
            throw new MailSendException('Attachment is empty.', 'MAIL_ATTACHMENT_EMPTY');
        }

        if ($size > $this->maxAttachmentBytes) {
            throw new MailSendException('Attachment exceeds the size limit.', 'MAIL_ATTACHMENT_TOO_LARGE');
        }

        $extension = strtolower(pathinfo($fileName, \PATHINFO_EXTENSION));
        $allowedMimeTypes = self::ALLOWED_TYPES[$extension] ?? null;

        if (null === $allowedMimeTypes) {
            throw new MailSendException('Attachment type is not allowed.', 'MAIL_ATTACHMENT_TYPE_NOT_ALLOWED');
        }

        $mimeType = $this->detectMimeType($sourcePath);

        if (null === $mimeType) {
            throw new MailSendException('Attachment type is not allowed.', 'MAIL_ATTACHMENT_TYPE_NOT_ALLOWED');
        }

        if (!\in_array($mimeType, $allowedMimeTypes, true)) {
            if ('application/zip' !== $mimeType || !$this->isValidZipContainer($sourcePath, $extension)) {
                throw new MailSendException('Attachment type is not allowed.', 'MAIL_ATTACHMENT_TYPE_NOT_ALLOWED');
            }

            $mimeType = $this->resolveZipContainerMimeType($extension);
        }

        return new ValidatedAttachment($fileName, $mimeType, $size, $sourcePath);
    }

    public function assertTotalBytes(int $totalBytes): void
    {
        if ($totalBytes > $this->maxTotalBytes) {
            throw new MailSendException('Attachments exceed the total size limit.', 'MAIL_ATTACHMENT_TOTAL_TOO_LARGE');
        }
    }

    private function detectMimeType(string $sourcePath): ?string
    {
        $finfo = new \finfo(\FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($sourcePath);

        if (!\is_string($mimeType) || '' === trim($mimeType)) {
            return null;
        }

        return strtolower(trim($mimeType));
    }

    private function isValidZipContainer(string $sourcePath, string $extension): bool
    {
        $expectedPart = self::ZIP_CONTAINER_PARTS[$extension] ?? null;
        $expectedOdfMime = self::ODF_MIMETYPES[$extension] ?? null;

        if (null === $expectedPart && null === $expectedOdfMime) {
            return false;
        }

        $zip = new \ZipArchive();

        if (true !== $zip->open($sourcePath)) {
            return false;
        }

        try {
            if (null !== $expectedPart) {
                return false !== $zip->locateName($expectedPart);
            }

            $mimetype = $zip->getFromName('mimetype', 128);

            return \is_string($mimetype) && trim($mimetype) === $expectedOdfMime;
        } finally {
            $zip->close();
        }
    }

    private function resolveZipContainerMimeType(string $extension): string
    {
        return self::ODF_MIMETYPES[$extension]
            ?? match ($extension) {
                'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                default => 'application/zip',
            };
    }
}
