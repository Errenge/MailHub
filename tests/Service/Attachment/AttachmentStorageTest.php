<?php

declare(strict_types=1);

namespace App\Tests\Service\Attachment;

use App\Service\Attachment\AttachmentStorage;
use PHPUnit\Framework\TestCase;

final class AttachmentStorageTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/mailhub-attachment-storage-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->directory)) {
            foreach (scandir($this->directory) ?: [] as $entry) {
                if ('.' === $entry || '..' === $entry) {
                    continue;
                }

                $path = $this->directory.'/'.$entry;

                if (is_link($path) || is_file($path)) {
                    @unlink($path);
                }
            }

            @rmdir($this->directory);
        }

        @unlink($this->directory.'-outside.txt');
    }

    public function testStoreResolveAndDeleteArePathSafe(): void
    {
        $storage = new AttachmentStorage($this->directory);

        $storagePath = $storage->store('content');
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $storagePath);
        $resolved = $storage->resolveExistingPath($storagePath);
        self::assertNotNull($resolved);
        self::assertSame('content', file_get_contents($resolved));

        self::assertNull($storage->resolveExistingPath('../outside.txt'));
        self::assertNull($storage->resolveExistingPath('/etc/passwd'));

        $storage->delete($storagePath);
        self::assertNull($storage->resolveExistingPath($storagePath));
    }

    public function testResolveDoesNotFollowSymlinksToFilesOutsideStorage(): void
    {
        $storage = new AttachmentStorage($this->directory);
        $storage->store('seed');
        $outside = $this->directory.'-outside.txt';
        file_put_contents($outside, 'secret');

        if (!@symlink($outside, $this->directory.'/link.txt')) {
            self::markTestSkipped('Symlinks are not supported in this environment.');
        }

        self::assertNull($storage->resolveExistingPath('link.txt'));
        $storage->delete('link.txt');
        self::assertFileExists($outside);
    }
}
