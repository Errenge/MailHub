<?php

declare(strict_types=1);

namespace App\Tests\Service\Imap;

use App\Service\Imap\Exception\ImapOperationException;
use App\Service\Imap\ImapEngineMailboxSession;
use App\Service\Imap\SafeImapConnection;
use App\Tests\Support\CallbackMessageQueryFactory;
use App\Tests\Support\RecordingFakeStream;
use DirectoryTree\ImapEngine\Collections\FolderCollection;
use DirectoryTree\ImapEngine\Collections\MessageCollection;
use DirectoryTree\ImapEngine\Collections\ResponseCollection;
use DirectoryTree\ImapEngine\Connection\ConnectionInterface;
use DirectoryTree\ImapEngine\Connection\ImapConnection;
use DirectoryTree\ImapEngine\Connection\ImapParser;
use DirectoryTree\ImapEngine\Connection\ImapTokenizer;
use DirectoryTree\ImapEngine\Connection\Responses\Data\ListData;
use DirectoryTree\ImapEngine\Connection\Responses\Data\ResponseCodeData;
use DirectoryTree\ImapEngine\Connection\Responses\TaggedResponse;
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

    public function testFetchMessageMapsTextHtmlAndAttachments(): void
    {
        $message = new FakeMessage(5, [], $this->rawMultipartMessage());
        $folder = new FakeFolder('INBOX', [], [$message], '/');
        $query = $this->createQueryStub([$message]);
        $factory = new CallbackMessageQueryFactory(static fn (): MessageQueryInterface => $query);
        $session = new ImapEngineMailboxSession(new FakeMailbox(folders: [$folder]), $factory);
        $session->listFolders();

        $remoteMessage = $session->fetchMessage('INBOX', 5);

        self::assertSame('Plain text body.', $remoteMessage->text);
        self::assertSame('<p>HTML <strong>body</strong>.</p>', $remoteMessage->html);
        self::assertCount(1, $remoteMessage->attachments);
        self::assertSame('file.pdf', $remoteMessage->attachments[0]->fileName);
        self::assertSame('application/pdf', $remoteMessage->attachments[0]->mimeType);
        self::assertFalse($remoteMessage->attachments[0]->inline);
        self::assertSame('PDF-CONTENT', $remoteMessage->attachments[0]->contents);
        self::assertSame([['path' => 'INBOX', 'uids' => [5]]], $factory->calls);
    }

    public function testFetchMessageMapsFetchFailureAndMissingMessage(): void
    {
        $folder = new FakeFolder('INBOX', [], [], '/');
        $query = $this->createStub(MessageQueryInterface::class);
        $query->method('withHeaders')->willReturn($query);
        $query->method('withBody')->willReturn($query);
        $query->method('leaveUnread')->willReturn($query);
        $query->method('get')->willThrowException(new EngineException('FETCH failed'));
        $factory = new CallbackMessageQueryFactory(static fn (): MessageQueryInterface => $query);
        $session = new ImapEngineMailboxSession(new FakeMailbox(folders: [$folder]), $factory);
        $session->listFolders();

        try {
            $session->fetchMessage('INBOX', 1);
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_MESSAGE_FETCH_FAILED', $exception->getErrorCode());
        }

        $emptyQuery = $this->createQueryStub([]);
        $emptyFactory = new CallbackMessageQueryFactory(static fn (): MessageQueryInterface => $emptyQuery);
        $emptySession = new ImapEngineMailboxSession(new FakeMailbox(folders: [$folder]), $emptyFactory);
        $emptySession->listFolders();

        try {
            $emptySession->fetchMessage('INBOX', 1);
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_MESSAGE_NOT_FOUND', $exception->getErrorCode());
        }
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

    public function testGetCapabilitiesNormalizesToUppercase(): void
    {
        $mailbox = $this->createStub(MailboxInterface::class);
        $mailbox->method('connected')->willReturn(true);
        $mailbox->method('capabilities')->willReturn(['imap4rev1', 'move', 'uidplus']);
        $session = new ImapEngineMailboxSession($mailbox);

        self::assertSame(['IMAP4REV1', 'MOVE', 'UIDPLUS'], $session->getCapabilities());
    }

    public function testGetCapabilitiesMapsFailure(): void
    {
        $mailbox = $this->createStub(MailboxInterface::class);
        $mailbox->method('connected')->willReturn(true);
        $mailbox->method('capabilities')->willThrowException(new EngineException('CAPABILITY failed'));
        $session = new ImapEngineMailboxSession($mailbox);

        try {
            $session->getCapabilities();
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_CAPABILITY_FAILED', $exception->getErrorCode());
        }
    }

    public function testGetCapabilitiesMapsNonLibraryFailure(): void
    {
        $mailbox = $this->createStub(MailboxInterface::class);
        $mailbox->method('connected')->willReturn(true);
        $mailbox->method('capabilities')->willThrowException(new \RuntimeException('malformed CAPABILITY response'));
        $session = new ImapEngineMailboxSession($mailbox);

        try {
            $session->getCapabilities();
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_CAPABILITY_FAILED', $exception->getErrorCode());
        }
    }

    public function testFolderLookupDecodesStoredModifiedUtf7Path(): void
    {
        $lookup = null;
        $folder = $this->createStub(FolderInterface::class);
        $folder->method('path')->willReturn('Entw&APw-rfe');
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('store')->willReturn(new ResponseCollection());
        $mailbox = $this->createStub(MailboxInterface::class);
        $mailbox->method('connected')->willReturn(true);
        $mailbox->method('connection')->willReturn($connection);
        $folder->method('mailbox')->willReturn($mailbox);
        $repository = $this->createStub(FolderRepositoryInterface::class);
        $repository->method('find')->willReturnCallback(static function (string $path) use (&$lookup, $folder): FolderInterface {
            $lookup = $path;

            return $folder;
        });
        $mailbox->method('folders')->willReturn($repository);
        $session = new ImapEngineMailboxSession($mailbox);

        $session->storeFlag('Entw&APw-rfe', 3, '\\Seen', true);

        self::assertSame('Entwürfe', $lookup);
    }

    public function testMoveUidSendsMoveAndReturnsCopyUidWhenPresent(): void
    {
        $calledArguments = null;
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('move')->willReturnCallback(static function (string $folder, array|int $from) use (&$calledArguments): TaggedResponse {
            $calledArguments = [$folder, $from];

            return new TaggedResponse([
                new Atom('TAG1'),
                new Atom('OK'),
                new ResponseCodeData([new Atom('COPYUID'), new Number('38505'), new Number('304'), new Number('3958')]),
                new Atom('Done'),
            ]);
        });
        [$session] = $this->createSessionForStatus($connection);

        self::assertSame(3958, $session->moveUid('INBOX', 5, 'Archive'));
        self::assertSame(['Archive', 5], $calledArguments);
    }

    public function testMoveUidMapsFailure(): void
    {
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('move')->willThrowException(new EngineException('MOVE failed'));
        [$session] = $this->createSessionForStatus($connection);

        try {
            $session->moveUid('INBOX', 5, 'Archive');
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_MOVE_FAILED', $exception->getErrorCode());
        }
    }

    public function testMoveUidParsesCopyUidFromRealMoveResponse(): void
    {
        [$connection, $stream] = $this->createSafeConnection([
            '* OK [COPYUID 38505 304 3958] Moved',
            'TAG1 OK MOVE completed',
        ]);
        [$session] = $this->createSessionForStatus($connection);

        self::assertSame(3958, $session->moveUid('INBOX', 304, 'Archive'));
        self::assertSame(["TAG1 UID MOVE 304 \"Archive\"\r\n"], $stream->writtenLines());
    }

    public function testCopyUidMapsFailure(): void
    {
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('copy')->willThrowException(new EngineException('COPY failed'));
        [$session] = $this->createSessionForStatus($connection);

        try {
            $session->copyUid('INBOX', 5, 'Archive');
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_COPY_FAILED', $exception->getErrorCode());
        }
    }

    public function testStoreFlagMapsFlagAndMode(): void
    {
        $calls = [];
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('store')->willReturnCallback(static function (array|string $flags, array|int $from, ?int $to = null, ?string $mode = null) use (&$calls): ResponseCollection {
            $calls[] = ['flags' => $flags, 'uid' => $from, 'mode' => $mode];

            return new ResponseCollection();
        });
        [$session] = $this->createSessionForStatus($connection);

        $session->storeFlag('INBOX', 3, '\\seen', true);
        $session->storeFlag('INBOX', 3, '\\Flagged', false);

        self::assertSame([
            ['flags' => ['\\Seen'], 'uid' => 3, 'mode' => '+'],
            ['flags' => ['\\Flagged'], 'uid' => 3, 'mode' => '-'],
        ], $calls);
    }

    public function testStoreFlagRejectsUnsupportedFlagWithoutCommand(): void
    {
        $connection = $this->createStub(ConnectionInterface::class);
        [$session] = $this->createSessionForStatus($connection);

        try {
            $session->storeFlag('INBOX', 3, '\\Answered', true);
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_FLAG_UNSUPPORTED', $exception->getErrorCode());
        }
    }

    public function testStoreFlagMapsFailure(): void
    {
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('store')->willThrowException(new EngineException('STORE failed'));
        [$session] = $this->createSessionForStatus($connection);

        try {
            $session->storeFlag('INBOX', 3, '\\Seen', true);
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_FLAG_UPDATE_FAILED', $exception->getErrorCode());
        }
    }

    public function testUidExpungeRejectsConnectionWithoutTargetedExpunge(): void
    {
        $connection = $this->createStub(ConnectionInterface::class);
        [$session] = $this->createSessionForStatus($connection);

        try {
            $session->uidExpunge('INBOX', 7);
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_UID_EXPUNGE_UNSUPPORTED', $exception->getErrorCode());
        }
    }

    public function testUidExpungeUsesTargetedUidExpungeCommand(): void
    {
        [$connection, $stream] = $this->createSafeConnection(['TAG1 OK UID EXPUNGE completed']);
        [$session] = $this->createSessionForStatus($connection);

        $session->uidExpunge('INBOX', 17);

        self::assertSame(["TAG1 UID EXPUNGE 17\r\n"], $stream->writtenLines());
    }

    public function testAppendMessageForwardsRawMessageAndFlags(): void
    {
        $calledArguments = null;
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('append')->willReturnCallback(static function (string $folder, string $message, ?array $flags = null) use (&$calledArguments): TaggedResponse {
            $calledArguments = [$folder, $message, $flags];

            return new TaggedResponse([new Atom('TAG1'), new Atom('OK'), new Atom('Done')]);
        });
        [$session] = $this->createSessionForStatus($connection);

        $session->appendMessage('Sent', "Subject: Hi\r\n\r\nBody", ['\\Seen']);

        self::assertSame(['Sent', "Subject: Hi\r\n\r\nBody", ['\\Seen']], $calledArguments);
    }

    public function testAppendMessageMapsFailure(): void
    {
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('append')->willThrowException(new EngineException('APPEND failed'));
        [$session] = $this->createSessionForStatus($connection);

        try {
            $session->appendMessage('Sent', 'raw-message', ['\\Seen']);
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_APPEND_FAILED', $exception->getErrorCode());
        }
    }

    public function testUidExpungeMapsFailureWithoutGlobalExpunge(): void
    {
        [$connection, $stream] = $this->createSafeConnection(['TAG1 NO UID EXPUNGE failed']);
        [$session] = $this->createSessionForStatus($connection);

        try {
            $session->uidExpunge('INBOX', 17);
            self::fail('Expected ImapOperationException.');
        } catch (ImapOperationException $exception) {
            self::assertSame('IMAP_EXPUNGE_FAILED', $exception->getErrorCode());
        }

        self::assertSame(["TAG1 UID EXPUNGE 17\r\n"], $stream->writtenLines());
    }

    /**
     * @param list<string> $responses
     *
     * @return array{0: SafeImapConnection, 1: RecordingFakeStream}
     */
    private function createSafeConnection(array $responses): array
    {
        $stream = new RecordingFakeStream();
        $stream->open();
        $stream->feed($responses);
        $connection = new SafeImapConnection($stream);
        $setParser = new \ReflectionMethod(ImapConnection::class, 'setParser');
        $setParser->invoke($connection, new ImapParser(new ImapTokenizer($stream)));

        return [$connection, $stream];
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
            'withBody',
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

    private function rawMultipartMessage(): string
    {
        return implode("\r\n", [
            'From: sender@example.com',
            'To: recipient@example.com',
            'Subject: Multipart',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="outer"',
            '',
            '--outer',
            'Content-Type: multipart/alternative; boundary="inner"',
            '',
            '--inner',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Plain text body.',
            '--inner',
            'Content-Type: text/html; charset=UTF-8',
            '',
            '<p>HTML <strong>body</strong>.</p>',
            '--inner--',
            '--outer',
            'Content-Type: application/pdf; name="file.pdf"',
            'Content-Disposition: attachment; filename="file.pdf"',
            'Content-Transfer-Encoding: base64',
            '',
            base64_encode('PDF-CONTENT'),
            '--outer--',
        ]);
    }
}
