<?php

declare(strict_types=1);

namespace App\Tests\Service\Imap;

use App\Service\Imap\Exception\ImapOperationException;
use App\Service\Imap\ImapEngineMailboxSession;
use App\Tests\Support\CallbackMessageQueryFactory;
use DirectoryTree\ImapEngine\Collections\FolderCollection;
use DirectoryTree\ImapEngine\Collections\MessageCollection;
use DirectoryTree\ImapEngine\Connection\ConnectionInterface;
use DirectoryTree\ImapEngine\Connection\Responses\Data\ListData;
use DirectoryTree\ImapEngine\Connection\Responses\UntaggedResponse;
use DirectoryTree\ImapEngine\Connection\Tokens\Atom;
use DirectoryTree\ImapEngine\Connection\Tokens\Number;
use DirectoryTree\ImapEngine\Exceptions\Exception as EngineException;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\FolderRepositoryInterface;
use DirectoryTree\ImapEngine\MailboxInterface;
use DirectoryTree\ImapEngine\MessageInterface;
use DirectoryTree\ImapEngine\MessageQueryInterface;
use DirectoryTree\ImapEngine\Testing\FakeFolder;
use DirectoryTree\ImapEngine\Testing\FakeMailbox;
use DirectoryTree\ImapEngine\Testing\FakeMessage;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class ImapEngineMailboxSessionTest extends TestCase
{
    public function testListFoldersMapsFolders(): void
    {
        $mailbox = new FakeMailbox(folders: [
            new FakeFolder('INBOX', ['\HasNoChildren'], [], '/'),
            new FakeFolder('INBOX/Sent', ['\Sent'], [], '/'),
        ]);
        $session = new ImapEngineMailboxSession($mailbox);

        $folders = $session->listFolders();

        self::assertCount(2, $folders);
        self::assertSame('INBOX', $folders[0]->path);
        self::assertSame('INBOX', $folders[0]->name);
        self::assertSame('/', $folders[0]->delimiter);
        self::assertSame(['\HasNoChildren'], $folders[0]->flags);
        self::assertSame('INBOX/Sent', $folders[1]->path);
        self::assertSame(['\Sent'], $folders[1]->flags);
    }

    public function testListUidsSortsAndDeduplicates(): void
    {
        $folder = new FakeFolder('INBOX', [], [
            new FakeMessage(3),
            new FakeMessage(1),
            new FakeMessage(3),
            new FakeMessage(2),
        ], '/');
        $session = new ImapEngineMailboxSession(new FakeMailbox(folders: [$folder]));
        $session->listFolders();

        self::assertSame([1, 2, 3], $session->listUids('INBOX'));
    }

    public function testFetchHeadersMapsMessageFieldsAndNormalizesDateToUtc(): void
    {
        $message = new FakeMessage(11, ['\Seen', '\Flagged'], $this->rawMessage(), 2048);
        $folder = new FakeFolder('INBOX', [], [$message], '/');
        $query = $this->createQueryStub([$message]);
        $factory = new CallbackMessageQueryFactory(static fn (): MessageQueryInterface => $query);
        $session = new ImapEngineMailboxSession(new FakeMailbox(folders: [$folder]), $factory);
        $session->listFolders();

        $headers = $session->fetchHeaders('INBOX', [11]);

        self::assertCount(1, $headers);
        $header = $headers[0];
        self::assertSame(11, $header->uid);
        self::assertSame('msg-1@example.com', $header->messageId);
        self::assertSame('Hello Subject', $header->subject);
        self::assertSame('sender@example.com', $header->fromAddresses[0]->email);
        self::assertSame('Sender Name', $header->fromAddresses[0]->name);
        self::assertSame('recipient@example.com', $header->toAddresses[0]->email);
        self::assertSame('cc@example.com', $header->ccAddresses[0]->email);
        self::assertSame('reply@example.com', $header->replyToAddresses[0]->email);
        self::assertSame('parent@example.com', $header->inReplyTo);
        self::assertSame(['root@example.com', 'parent@example.com'], $header->references);
        self::assertNotNull($header->date);
        self::assertSame('2026-12-22 10:00:00', $header->date->format('Y-m-d H:i:s'));
        self::assertSame('UTC', $header->date->getTimezone()->getName());
        self::assertSame(2048, $header->size);
        self::assertSame(['\Seen', '\Flagged'], $header->flags);
        self::assertTrue($header->isRead());
        self::assertTrue($header->isFlagged());
        self::assertFalse($header->hasAttachments);
        self::assertSame([['path' => 'INBOX', 'uids' => [11]]], $factory->calls);
    }

    public function testFetchHeadersUsesBatchesOfFifty(): void
    {
        $folder = new FakeFolder('INBOX', [], [], '/');
        $query = $this->createQueryStub([]);
        $factory = new CallbackMessageQueryFactory(static fn (): MessageQueryInterface => $query);
        $session = new ImapEngineMailboxSession(new FakeMailbox(folders: [$folder]), $factory);
        $session->listFolders();

        self::assertSame([], $session->fetchHeaders('INBOX', range(1, 120)));

        self::assertCount(3, $factory->calls);
        self::assertSame(range(1, 50), $factory->calls[0]['uids']);
        self::assertSame(range(51, 100), $factory->calls[1]['uids']);
        self::assertSame(range(101, 120), $factory->calls[2]['uids']);
    }

    public function testFetchHeadersReturnsEmptyWithoutQueryForEmptyUids(): void
    {
        $folder = new FakeFolder('INBOX', [], [], '/');
        $factory = new CallbackMessageQueryFactory(static fn (): MessageQueryInterface => throw new \LogicException('Should not be called.'));
        $session = new ImapEngineMailboxSession(new FakeMailbox(folders: [$folder]), $factory);
        $session->listFolders();

        self::assertSame([], $session->fetchHeaders('INBOX', []));
        self::assertSame([], $session->fetchFlags('INBOX', []));
        self::assertSame([], $factory->calls);
    }

    public function testFetchFlagsMapsFlagsAndUsesBatches(): void
    {
        $messages = [new FakeMessage(2, ['\Seen']), new FakeMessage(5, ['\Flagged', '\Answered'])];
        $folder = new FakeFolder('INBOX', [], $messages, '/');
        $query = $this->createQueryStub($messages);
        $factory = new CallbackMessageQueryFactory(static fn (): MessageQueryInterface => $query);
        $session = new ImapEngineMailboxSession(new FakeMailbox(folders: [$folder]), $factory);
        $session->listFolders();

        $flags = $session->fetchFlags('INBOX', range(1, 201));

        self::assertSame([2 => ['\Seen'], 5 => ['\Flagged', '\Answered']], $flags);
        self::assertCount(2, $factory->calls);
        self::assertCount(200, $factory->calls[0]['uids']);
        self::assertSame([201], $factory->calls[1]['uids']);
    }

    public function testFetchHeadersMapsFetchFailure(): void
    {
        $folder = new FakeFolder('INBOX', [], [], '/');
        $query = $this->createStub(MessageQueryInterface::class);
        $query->method('withHeaders')->willReturn($query);
        $query->method('withFlags')->willReturn($query);
        $query->method('withSize')->willReturn($query);
        $query->method('withBodyStructure')->willReturn($query);
        $query->method('withoutBody')->willReturn($query);
        $query->method('leaveUnread')->willReturn($query);
        $query->method('get')->willThrowException(new EngineException('FETCH failed'));
        $factory = new CallbackMessageQueryFactory(static fn (): MessageQueryInterface => $query);
        $session = new ImapEngineMailboxSession(new FakeMailbox(folders: [$folder]), $factory);
        $session->listFolders();

        try {
            $session->fetchHeaders('INBOX', [1]);
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_HEADER_FETCH_FAILED', $exception->getErrorCode());
        }
    }

    public function testFetchHeadersMapsParseFailure(): void
    {
        $brokenMessage = $this->createStub(MessageInterface::class);
        $brokenMessage->method('uid')->willReturn(1);
        $brokenMessage->method('from')->willThrowException(new \RuntimeException('malformed header'));
        $folder = new FakeFolder('INBOX', [], [], '/');
        $query = $this->createQueryStub([$brokenMessage]);
        $factory = new CallbackMessageQueryFactory(static fn (): MessageQueryInterface => $query);
        $session = new ImapEngineMailboxSession(new FakeMailbox(folders: [$folder]), $factory);
        $session->listFolders();

        try {
            $session->fetchHeaders('INBOX', [1]);
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_HEADER_PARSE_FAILED', $exception->getErrorCode());
        }
    }

    public function testFetchFlagsMapsFetchFailure(): void
    {
        $folder = new FakeFolder('INBOX', [], [], '/');
        $query = $this->createStub(MessageQueryInterface::class);
        $query->method('withFlags')->willReturn($query);
        $query->method('withoutHeaders')->willReturn($query);
        $query->method('withoutSize')->willReturn($query);
        $query->method('withoutBody')->willReturn($query);
        $query->method('withoutBodyStructure')->willReturn($query);
        $query->method('leaveUnread')->willReturn($query);
        $query->method('get')->willThrowException(new EngineException('FETCH failed'));
        $factory = new CallbackMessageQueryFactory(static fn (): MessageQueryInterface => $query);
        $session = new ImapEngineMailboxSession(new FakeMailbox(folders: [$folder]), $factory);
        $session->listFolders();

        try {
            $session->fetchFlags('INBOX', [1]);
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_FLAG_FETCH_FAILED', $exception->getErrorCode());
        }
    }

    public function testGetFolderStatusRequestsHighestModseq(): void
    {
        $calledArguments = null;
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('status')->willReturnCallback(function (string $folder, array $arguments) use (&$calledArguments) {
            $calledArguments = [$folder, $arguments];

            return $this->statusResponse([
                'UIDNEXT' => 42,
                'UIDVALIDITY' => 100,
                'HIGHESTMODSEQ' => 77,
            ]);
        });
        [$session] = $this->createSessionForStatus($connection);

        $status = $session->getFolderStatus('INBOX');

        self::assertSame(['INBOX', ['UIDNEXT', 'UIDVALIDITY', 'HIGHESTMODSEQ']], $calledArguments);
        self::assertSame(100, $status->uidValidity);
        self::assertSame(42, $status->uidNext);
        self::assertSame(77, $status->highestModseq);
    }

    public function testGetFolderStatusRejectsMissingUidValidity(): void
    {
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('status')->willReturn($this->statusResponse(['UIDNEXT' => 42]));
        [$session] = $this->createSessionForStatus($connection);

        try {
            $session->getFolderStatus('INBOX');
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_STATUS_INVALID', $exception->getErrorCode());
        }
    }

    public function testGetFolderStatusMapsFailure(): void
    {
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('status')->willThrowException(new EngineException('STATUS failed'));
        [$session] = $this->createSessionForStatus($connection);

        try {
            $session->getFolderStatus('INBOX');
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_STATUS_FAILED', $exception->getErrorCode());
        }
    }

    public function testListUidsMapsFailure(): void
    {
        $connection = $this->createStub(ConnectionInterface::class);
        [$session, $folder] = $this->createSessionForStatus($connection);
        $folder->method('messages')->willThrowException(new EngineException('SEARCH failed'));

        try {
            $session->listUids('INBOX');
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_UID_LIST_FAILED', $exception->getErrorCode());
        }
    }

    /**
     * @param list<MessageInterface> $messages
     */
    private function createQueryStub(array $messages): MessageQueryInterface
    {
        $query = $this->createStub(MessageQueryInterface::class);

        foreach ([
            'withHeaders',
            'withFlags',
            'withSize',
            'withBodyStructure',
            'withoutBody',
            'leaveUnread',
            'withoutHeaders',
            'withoutSize',
            'withoutBodyStructure',
        ] as $method) {
            $query->method($method)->willReturn($query);
        }

        $query->method('get')->willReturn(new MessageCollection($messages));

        return $query;
    }

    /**
     * @return array{0: ImapEngineMailboxSession, 1: FolderInterface&Stub}
     */
    private function createSessionForStatus(ConnectionInterface $connection): array
    {
        $folder = $this->createStub(FolderInterface::class);
        $folder->method('path')->willReturn('INBOX');
        $folder->method('name')->willReturn('INBOX');
        $folder->method('delimiter')->willReturn('/');
        $folder->method('flags')->willReturn([]);
        $mailbox = $this->createStub(MailboxInterface::class);
        $mailbox->method('connected')->willReturn(true);
        $mailbox->method('connection')->willReturn($connection);
        $folder->method('mailbox')->willReturn($mailbox);
        $repository = $this->createStub(FolderRepositoryInterface::class);
        $repository->method('get')->willReturn(new FolderCollection([$folder]));
        $mailbox->method('folders')->willReturn($repository);
        $session = new ImapEngineMailboxSession($mailbox);
        $session->listFolders();

        return [$session, $folder];
    }

    /**
     * @param array<string, int> $values
     */
    private function statusResponse(array $values): UntaggedResponse
    {
        $tokens = [];

        foreach ($values as $key => $value) {
            $tokens[] = new Atom($key);
            $tokens[] = new Number((string) $value);
        }

        return new UntaggedResponse([
            new Atom('*'),
            new Atom('STATUS'),
            new Atom('INBOX'),
            new ListData($tokens),
        ]);
    }

    private function rawMessage(): string
    {
        return implode("\r\n", [
            'From: "Sender Name" <sender@example.com>',
            'To: recipient@example.com',
            'Cc: cc@example.com',
            'Reply-To: "Reply" <reply@example.com>',
            'Subject: Hello Subject',
            'Date: Tue, 22 Dec 2026 12:00:00 +0200',
            'Message-ID: <msg-1@example.com>',
            'In-Reply-To: <parent@example.com>',
            'References: <root@example.com> <parent@example.com>',
            '',
            'Body text.',
        ]);
    }
}
