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

    /**
     * Returns the server capabilities uppercased.
     *
     * @return list<string>
     *
     * @throws ImapException
     */
    public function getCapabilities(): array;

    /**
     * Returns the new UID in the target folder when the server reports COPYUID.
     *
     * @throws ImapException
     */
    public function moveUid(string $path, int $uid, string $targetPath): ?int;

    /**
     * Returns the new UID in the target folder when the server reports COPYUID.
     *
     * @throws ImapException
     */
    public function copyUid(string $path, int $uid, string $targetPath): ?int;

    /**
     * Adds or removes a single message flag.
     *
     * @throws ImapException
     */
    public function storeFlag(string $path, int $uid, string $flag, bool $add): void;

    /**
     * Expunges only the given UID via UID EXPUNGE (requires UIDPLUS). Never uses global EXPUNGE.
     *
     * @throws ImapException
     */
    public function uidExpunge(string $path, int $uid): void;

    /**
     * Appends a raw RFC 822 message to a folder.
     *
     * @param list<string> $flags
     *
     * @throws ImapException
     */
    public function appendMessage(string $path, string $rawMessage, array $flags = []): void;

    public function close(): void;
}
