<?php

declare(strict_types=1);

namespace App\Tests\Service\Imap;

use App\Service\Imap\RemoteFolder;
use PHPUnit\Framework\TestCase;

final class RemoteFolderTest extends TestCase
{
    public function testHasFlagIsCaseInsensitive(): void
    {
        $folder = new RemoteFolder('INBOX/Sent', 'Sent', '/', ['\Sent', '\HasNoChildren']);

        self::assertTrue($folder->hasFlag('\Sent'));
        self::assertTrue($folder->hasFlag('\sent'));
        self::assertFalse($folder->hasFlag('\Trash'));
    }
}
