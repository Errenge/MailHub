<?php

declare(strict_types=1);

namespace App\Service\Imap;

use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\Support\Str;

/**
 * ImapConnection extension providing targeted UID EXPUNGE (RFC 4315).
 * Never falls back to global EXPUNGE.
 */
final class SafeImapConnection extends ImapConnection
{
    public function uidExpunge(int $uid): void
    {
        $this->send('UID EXPUNGE', [Str::set($uid)], $tag);
        $this->assertTaggedResponse($tag);
    }
}
