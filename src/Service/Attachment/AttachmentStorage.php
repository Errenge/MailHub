<?php

declare(strict_types=1);

namespace App\Service\Attachment;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class AttachmentStorage
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/var/attachments')]
        private string $directory,
    ) {
    }

    public function store(string $contents): string
    {
        $this->ensureDirectoryExists();

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $fileName = bin2hex(random_bytes(16));
            $fullPath = $this->directory.\DIRECTORY_SEPARATOR.$fileName;

            if (file_exists($fullPath)) {
                continue;
            }

            if (false === file_put_contents($fullPath, $contents, \LOCK_EX)) {
                throw new \RuntimeException('Could not store attachment file.');
            }

            return $fileName;
        }

        throw new \RuntimeException('Could not allocate a unique attachment file name.');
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
     * @return list<string> relative paths below the attachments directory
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

            $relativePath = str_replace(
                '\\',
                '/',
                substr($file->getPathname(), \strlen(rtrim($this->directory, '/\\')) + 1),
            );
            $files[] = $relativePath;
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

        if (!mkdir($this->directory, 0777, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Could not create attachments directory.');
        }
    }
}
