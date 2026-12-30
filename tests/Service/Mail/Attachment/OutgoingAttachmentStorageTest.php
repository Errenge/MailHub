<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Attachment;

use App\Service\Mail\Attachment\OutgoingAttachmentStorage;
use App\Service\Mail\Exception\MailSendException;
use PHPUnit\Framework\TestCase;

final class OutgoingAttachmentStorageTest extends TestCase
{
    private string $baseDirectory;
    private string $storageDirectory;

    protected function setUp(): void
    {
        $this->baseDirectory = sys_get_temp_dir().'/mailhub-outgoing-test-'.bin2hex(random_bytes(8));
        $this->storageDirectory = $this->baseDirectory.'/mail-attachments';
        mkdir($this->baseDirectory, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->baseDirectory);
    }

    public function testStoresCopiesListsAndDeletesFiles(): void
    {
        $storage = new OutgoingAttachmentStorage($this->storageDirectory);
        $source = $this->baseDirectory.'/source.txt';
        file_put_contents($source, 'attachment data');

        $storedPath = $storage->storeFile($source);

        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $storedPath);
        self::assertSame([$storedPath], $storage->listStoredFiles());
        $resolved = $storage->resolveExistingPath($storedPath);
        self::assertNotNull($resolved);
        self::assertSame('attachment data', file_get_contents($resolved));
        self::assertFileExists($source);

        $storage->delete($storedPath);

        self::assertNull($storage->resolveExistingPath($storedPath));
        self::assertSame([], $storage->listStoredFiles());
    }

    public function testRejectsMissingSourceAndPathTraversal(): void
    {
        $storage = new OutgoingAttachmentStorage($this->storageDirectory);
        $sentinel = $this->baseDirectory.'/sentinel.txt';
        file_put_contents($sentinel, 'keep');

        try {
            $storage->storeFile($this->baseDirectory.'/missing.txt');
            self::fail('Expected MailSendException.');
        } catch (MailSendException $exception) {
            self::assertSame('MAIL_ATTACHMENT_STORE_FAILED', $exception->getErrorCode());
        }

        self::assertNull($storage->resolveExistingPath('../sentinel.txt'));
        $storage->delete('../sentinel.txt');
        self::assertFileExists($sentinel);
        self::assertSame([], $storage->listStoredFiles());

        $source = $this->baseDirectory.'/source.txt';
        file_put_contents($source, 'content');
        $link = $this->baseDirectory.'/link.txt';
        symlink($source, $link);

        try {
            $storage->storeFile($link);
            self::fail('Expected MailSendException.');
        } catch (MailSendException $exception) {
            self::assertSame('MAIL_ATTACHMENT_STORE_FAILED', $exception->getErrorCode());
        } finally {
            unlink($link);
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }

        rmdir($directory);
    }
}
