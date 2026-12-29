<?php

declare(strict_types=1);

namespace App\Service\Imap;

use App\Service\Imap\Exception\ImapException;

interface MailboxSessionInterface
{
    /**
     * @return list<RemoteFolder>
     *
     * @throws ImapException
     */
    public function listFolders(): array;

    /**
     * @throws ImapException
     */
    public function getFolderStatus(string $path): RemoteFolderStatus;

    /**
     * @return list<int>
     *
     * @throws ImapException
     */
    public function listUids(string $path): array;

    /**
     * @param list<int> $uids
     *
     * @return list<RemoteMessageHeader>
     *
     * @throws ImapException
     */
    public function fetchHeaders(string $path, array $uids): array;

    /**
     * @param list<int> $uids
     *
     * @return array<int, list<string>> keyed by UID
     *
     * @throws ImapException
     */
    public function fetchFlags(string $path, array $uids): array;

    /**
     * Fetches the full MIME body and attachments of one message.
     *
     * @throws ImapException
     */
    public function fetchMessage(string $path, int $uid): RemoteMessage;

    public function close(): void;
}
