<?php

declare(strict_types=1);

namespace App\Tests\Support;

use DirectoryTree\ImapEngine\Connection\Streams\FakeStream;

final class RecordingFakeStream extends FakeStream
{
    /**
     * @return list<string>
     */
    public function writtenLines(): array
    {
        return array_values($this->written);
    }
}
