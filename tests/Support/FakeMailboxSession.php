<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Imap\Exception\ImapException;
use App\Service\Imap\Exception\ImapOperationException;
use App\Service\Imap\MailboxSessionInterface;
use App\Service\Imap\RemoteFolder;
use App\Service\Imap\RemoteFolderStatus;
use App\Service\Imap\RemoteMessage;
use App\Service\Imap\RemoteMessageHeader;

final class FakeMailboxSession implements MailboxSessionInterface
{
    /** @var list<RemoteFolder> */
    public array $folders = [];

    /** @var array<string, RemoteFolderStatus> */
    public array $statuses = [];

    /** @var array<string, array<int, RemoteMessageHeader>> */
    public array $headers = [];

    /** @var array<string, array<int, list<string>>> */
    public array $flags = [];

    /** @var array<string, array<int, RemoteMessage>> */
    public array $remoteMessages = [];

    public int $fetchMessageCalls = 0;

    public ?ImapException $fetchMessageFailure = null;

    public bool $closed = false;

    public ?\Throwable $listFoldersFailure = null;

    public function addFolder(RemoteFolder $folder, RemoteFolderStatus $status): void
    {
        $this->folders[] = $folder;
        $this->statuses[$folder->path] = $status;
    }

    public function removeFolder(string $path): void
    {
        $this->folders = array_values(array_filter(
            $this->folders,
            static fn (RemoteFolder $folder): bool => $folder->path !== $path,
        ));
    }

    /**
     * @param list<string>|null $flags
     */
    public function setMessage(string $path, RemoteMessageHeader $header, ?array $flags = null): void
    {
        $this->headers[$path][$header->uid] = $header;
        $this->flags[$path][$header->uid] = $flags ?? $header->flags;
    }

    public function removeMessage(string $path, int $uid): void
    {
        unset($this->headers[$path][$uid], $this->flags[$path][$uid]);
    }

    /**
     * @param list<string> $flags
     */
    public function setFlags(string $path, int $uid, array $flags): void
    {
        $this->flags[$path][$uid] = $flags;
    }

    public function listFolders(): array
    {
        if (null !== $this->listFoldersFailure) {
            throw $this->listFoldersFailure;
        }

        return $this->folders;
    }

    public function getFolderStatus(string $path): RemoteFolderStatus
    {
        return $this->statuses[$path] ?? throw new ImapOperationException('Folder status not configured.', 'IMAP_STATUS_INVALID');
    }

    public function listUids(string $path): array
    {
        $uids = array_map('intval', array_keys($this->headers[$path] ?? []));
        sort($uids, \SORT_NUMERIC);

        return $uids;
    }

    public function fetchHeaders(string $path, array $uids): array
    {
        $result = [];

        foreach ($uids as $uid) {
            if (isset($this->headers[$path][$uid])) {
                $result[] = $this->headers[$path][$uid];
            }
        }

        return $result;
    }

    public function fetchFlags(string $path, array $uids): array
    {
        /** @var array<int, list<string>> $result */
        $result = [];

        foreach ($uids as $uid) {
            if (isset($this->flags[$path][$uid])) {
                $result[$uid] = $this->flags[$path][$uid];
            }
        }

        return $result;
    }

    public function fetchMessage(string $path, int $uid): RemoteMessage
    {
        ++$this->fetchMessageCalls;

        if (null !== $this->fetchMessageFailure) {
            throw $this->fetchMessageFailure;
        }

        return $this->remoteMessages[$path][$uid]
            ?? throw new ImapOperationException('IMAP message not found.', 'IMAP_MESSAGE_NOT_FOUND');
    }

    public function setRemoteMessage(string $path, int $uid, RemoteMessage $message): void
    {
        $this->remoteMessages[$path][$uid] = $message;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
