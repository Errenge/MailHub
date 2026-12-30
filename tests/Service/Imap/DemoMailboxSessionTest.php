<?php

declare(strict_types=1);

namespace App\Tests\Service\Imap;

use App\Service\Imap\DemoMailboxSession;
use App\Service\Imap\Exception\ImapConnectionException;
use App\Service\Imap\MailboxSessionInterface;
use App\Service\Imap\RemoteFolderStatus;
use App\Service\Imap\RemoteMessage;
use PHPUnit\Framework\TestCase;

final class DemoMailboxSessionTest extends TestCase
{
    public function testActionsSucceedWithoutTouchingRemoteSession(): void
    {
        $inner = new class implements MailboxSessionInterface {
            public int $closed = 0;

            public function listFolders(): array
            {
                throw new ImapConnectionException('offline', 'IMAP_CONNECTION_FAILED');
            }

            public function getFolderStatus(string $path): RemoteFolderStatus
            {
                throw new ImapConnectionException('offline', 'IMAP_CONNECTION_FAILED');
            }

            public function listUids(string $path): array
            {
                throw new ImapConnectionException('offline', 'IMAP_CONNECTION_FAILED');
            }

            public function fetchHeaders(string $path, array $uids): array
            {
                throw new ImapConnectionException('offline', 'IMAP_CONNECTION_FAILED');
            }

            public function fetchFlags(string $path, array $uids): array
            {
                throw new ImapConnectionException('offline', 'IMAP_CONNECTION_FAILED');
            }

            public function fetchMessage(string $path, int $uid): RemoteMessage
            {
                throw new ImapConnectionException('offline', 'IMAP_CONNECTION_FAILED');
            }

            public function getCapabilities(): array
            {
                throw new ImapConnectionException('offline', 'IMAP_CONNECTION_FAILED');
            }

            public function moveUid(string $path, int $uid, string $targetPath): ?int
            {
                throw new ImapConnectionException('offline', 'IMAP_CONNECTION_FAILED');
            }

            public function copyUid(string $path, int $uid, string $targetPath): ?int
            {
                throw new ImapConnectionException('offline', 'IMAP_CONNECTION_FAILED');
            }

            public function storeFlag(string $path, int $uid, string $flag, bool $add): void
            {
                throw new ImapConnectionException('offline', 'IMAP_CONNECTION_FAILED');
            }

            public function uidExpunge(string $path, int $uid): void
            {
                throw new ImapConnectionException('offline', 'IMAP_CONNECTION_FAILED');
            }

            public function appendMessage(string $path, string $rawMessage, array $flags = []): void
            {
                throw new ImapConnectionException('offline', 'IMAP_CONNECTION_FAILED');
            }

            public function close(): void
            {
                ++$this->closed;
            }
        };
        $session = new DemoMailboxSession($inner);

        self::assertSame(['IMAP4REV1', 'MOVE', 'UIDPLUS'], $session->getCapabilities());
        self::assertSame(1101, $session->moveUid('INBOX', 101, 'Ablage'));
        self::assertSame(1202, $session->copyUid('INBOX', 202, 'Ablage'));
        $session->storeFlag('INBOX', 101, '\\Seen', true);
        $session->uidExpunge('INBOX', 101);
        $session->appendMessage('Sent', 'raw-message', ['\\Seen']);
        $session->close();

        self::assertSame(1, $inner->closed);
        self::assertSame('IMAP_CONNECTION_FAILED', $this->connectionError($session));
    }

    private function connectionError(DemoMailboxSession $session): string
    {
        try {
            $session->listFolders();
            self::fail('Expected ImapConnectionException.');
        } catch (ImapConnectionException $exception) {
            return $exception->getErrorCode();
        }
    }
}
