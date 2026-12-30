<?php

declare(strict_types=1);

namespace App\Service\Mail\Attachment;

use App\Service\Mail\Exception\MailSendException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Temporary storage for outgoing attachments below var/mail-attachments/
 * (outside the webroot). Files use random names and are deleted after send.
 */
final readonly class OutgoingAttachmentStorage
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/var/mail-attachments')]
        private string $directory,
    ) {
    }

    public function storeFile(string $sourcePath): string
    {
        if (!is_file($sourcePath) || !is_readable($sourcePath) || is_link($sourcePath)) {
            throw new MailSendException('Attachment could not be stored.', 'MAIL_ATTACHMENT_STORE_FAILED');
        }

        $this->ensureDirectoryExists();

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $fileName = bin2hex(random_bytes(16));
            $fullPath = $this->directory.\DIRECTORY_SEPARATOR.$fileName;

            if (file_exists($fullPath)) {
                continue;
            }

            if (!@copy($sourcePath, $fullPath)) {
                @unlink($fullPath);

                throw new MailSendException('Attachment could not be stored.', 'MAIL_ATTACHMENT_STORE_FAILED');
            }

            @chmod($fullPath, 0600);

            return $fileName;
        }

        throw new MailSendException('Attachment could not be stored.', 'MAIL_ATTACHMENT_STORE_FAILED');
    }

    public function resolveExistingPath(string $storagePath): ?string
    {
        $fullPath = $this->resolvePath($storagePath);

        if (null === $fullPath || !is_file($fullPath) || is_link($fullPath)) {
            return null;
        }

        return $fullPath;
    }

    public function delete(string $storagePath): void
    {
        $fullPath = $this->resolveExistingPath($storagePath);

        if (null !== $fullPath) {
            @unlink($fullPath);
        }
    }

    /**
     * @return list<string>
     */
    public function listStoredFiles(): array
    {
        if (!is_dir($this->directory)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->isLink()) {
                continue;
            }

            $files[] = str_replace(
                '\\',
                '/',
                substr($file->getPathname(), \strlen(rtrim($this->directory, '/\\')) + 1),
            );
        }

        sort($files);

        return $files;
    }

    private function resolvePath(string $storagePath): ?string
    {
        $relativePath = str_replace('\\', '/', $storagePath);

        if ('' === $relativePath
            || str_contains($relativePath, "\0")
            || str_starts_with($relativePath, '/')
            || 1 === preg_match('#(^|/)\.\.(/|$)#', $relativePath)
        ) {
            return null;
        }

        $baseDirectory = rtrim($this->directory, '/\\');
        $fullPath = $baseDirectory.\DIRECTORY_SEPARATOR.str_replace('/', \DIRECTORY_SEPARATOR, $relativePath);
        $realBase = realpath($baseDirectory);
        $realDirectory = realpath(\dirname($fullPath));

        if (false === $realBase || false === $realDirectory) {
            return null;
        }

        $basePrefix = rtrim($realBase, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR;

        if (!str_starts_with($realDirectory.\DIRECTORY_SEPARATOR, $basePrefix)) {
            return null;
        }

        return $fullPath;
    }

    private function ensureDirectoryExists(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        if (!mkdir($this->directory, 0700, true) && !is_dir($this->directory)) {
            throw new MailSendException('Attachment could not be stored.', 'MAIL_ATTACHMENT_STORE_FAILED');
        }
    }
}
