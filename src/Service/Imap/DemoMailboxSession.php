<?php

declare(strict_types=1);

namespace App\Service\Imap;

/**
 * Dev/test only wrapper for demo accounts without a real IMAP server.
 * Read/sync calls delegate to the real session (which fails fast for the
 * .invalid demo hosts); mail actions succeed locally so the UI is testable.
 */
final readonly class DemoMailboxSession implements MailboxSessionInterface
{
    public function __construct(
        private MailboxSessionInterface $inner,
    ) {
    }

    public function listFolders(): array
    {
        return $this->inner->listFolders();
    }

    public function getFolderStatus(string $path): RemoteFolderStatus
    {
        return $this->inner->getFolderStatus($path);
    }

    public function listUids(string $path): array
    {
        return $this->inner->listUids($path);
    }

    public function fetchHeaders(string $path, array $uids): array
    {
        return $this->inner->fetchHeaders($path, $uids);
    }

    public function fetchFlags(string $path, array $uids): array
    {
        return $this->inner->fetchFlags($path, $uids);
    }

    public function fetchMessage(string $path, int $uid): RemoteMessage
    {
        return $this->inner->fetchMessage($path, $uid);
    }

    public function getCapabilities(): array
    {
        return ['IMAP4REV1', 'MOVE', 'UIDPLUS'];
    }

    public function moveUid(string $path, int $uid, string $targetPath): int
    {
        return $this->nextDemoUid($uid);
    }

    public function copyUid(string $path, int $uid, string $targetPath): int
    {
        return $this->nextDemoUid($uid);
    }

    public function storeFlag(string $path, int $uid, string $flag, bool $add): void
    {
        // Demo messages only exist locally; the service updates the cached flags.
    }

    public function uidExpunge(string $path, int $uid): void
    {
        // Demo messages only exist locally; the service removes the cached message.
    }

    public function appendMessage(string $path, string $rawMessage, array $flags = []): void
    {
        // Demo accounts have no real Sent folder; sending is simulated in dev/test.
    }

    public function close(): void
    {
        $this->inner->close();
    }

    private function nextDemoUid(int $uid): int
    {
        return $uid + 1000;
    }
}
