<?php

declare(strict_types=1);

namespace App\Service\Imap;

use App\Service\Imap\Exception\ImapAuthenticationException;
use App\Service\Imap\Exception\ImapConnectionException;
use App\Service\Imap\Exception\ImapException;
use App\Service\Imap\Exception\ImapOperationException;
use DirectoryTree\ImapEngine\Address;
use DirectoryTree\ImapEngine\Connection\Responses\Data\ListData;
use DirectoryTree\ImapEngine\Connection\Responses\MessageResponseParser;
use DirectoryTree\ImapEngine\Connection\Responses\TaggedResponse;
use DirectoryTree\ImapEngine\Connection\Tokens\Token;
use DirectoryTree\ImapEngine\Exceptions\Exception as EngineException;
use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionException as EngineConnectionException;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\MailboxInterface;
use DirectoryTree\ImapEngine\MessageInterface;
use DirectoryTree\ImapEngine\Support\Str;
use ZBateson\MailMimeParser\Header\IHeader;

/**
 * Session bound to one ImapEngine mailbox. Wrapped exceptions may carry raw
 * server responses as "previous"; never log, serialize, or expose them.
 */
final class ImapEngineMailboxSession implements MailboxSessionInterface
{
    private const HEADER_BATCH_SIZE = 50;
    private const FLAG_BATCH_SIZE = 200;

    /**
     * @var array<string, FolderInterface>
     */
    private array $folders = [];

    public function __construct(
        private readonly MailboxInterface $mailbox,
        private readonly MessageQueryFactoryInterface $queryFactory = new ImapEngineMessageQueryFactory(),
    ) {
    }

    public function listFolders(): array
    {
        $this->ensureConnected();

        try {
            $folders = $this->mailbox->folders()->get();
        } catch (EngineException $exception) {
            throw new ImapOperationException('Could not retrieve IMAP folders.', 'IMAP_FOLDER_LIST_FAILED', $exception);
        }

        $result = [];

        foreach ($folders as $folder) {
            $this->folders[$folder->path()] = $folder;
            $result[] = new RemoteFolder(
                path: $folder->path(),
                name: $folder->name(),
                delimiter: $folder->delimiter(),
                flags: array_values(array_map(static fn (string $flag): string => $flag, $folder->flags())),
            );
        }

        return $result;
    }

    public function getFolderStatus(string $path): RemoteFolderStatus
    {
        $folder = $this->folder($path);

        try {
            $response = $folder->mailbox()->connection()->status($path, ['UIDNEXT', 'UIDVALIDITY', 'HIGHESTMODSEQ']);
            $data = $response->tokenAt(3);
        } catch (EngineException $exception) {
            throw new ImapOperationException('Could not retrieve IMAP folder status.', 'IMAP_STATUS_FAILED', $exception);
        }

        if (!$data instanceof ListData) {
            throw new ImapOperationException('IMAP server returned an invalid folder status.', 'IMAP_STATUS_INVALID');
        }

        $tokens = $data->tokens();
        $status = [];

        for ($index = 0; $index + 1 < \count($tokens); $index += 2) {
            $keyToken = $tokens[$index];
            $valueToken = $tokens[$index + 1];

            if (!$keyToken instanceof Token || !$valueToken instanceof Token) {
                throw new ImapOperationException('IMAP server returned an invalid folder status.', 'IMAP_STATUS_INVALID');
            }

            $status[strtoupper($keyToken->value)] = $valueToken->value;
        }

        $uidValidity = isset($status['UIDVALIDITY']) ? (int) $status['UIDVALIDITY'] : 0;

        if ($uidValidity <= 0) {
            throw new ImapOperationException('IMAP server did not return a valid UIDVALIDITY.', 'IMAP_STATUS_INVALID');
        }

        return new RemoteFolderStatus(
            uidValidity: $uidValidity,
            uidNext: isset($status['UIDNEXT']) ? (int) $status['UIDNEXT'] : null,
            highestModseq: isset($status['HIGHESTMODSEQ']) ? (int) $status['HIGHESTMODSEQ'] : null,
        );
    }

    public function listUids(string $path): array
    {
        $folder = $this->folder($path);

        try {
            $uids = [];

            foreach ($folder->messages()->uids() as $uid) {
                $uids[] = (int) $uid;
            }
        } catch (EngineException $exception) {
            throw new ImapOperationException('Could not list IMAP message UIDs.', 'IMAP_UID_LIST_FAILED', $exception);
        }

        sort($uids, \SORT_NUMERIC);

        return array_values(array_unique($uids));
    }

    public function fetchHeaders(string $path, array $uids): array
    {
        if ([] === $uids) {
            return [];
        }

        $folder = $this->folder($path);
        $result = [];

        foreach (array_chunk($uids, self::HEADER_BATCH_SIZE) as $chunk) {
            try {
                $messages = $this->queryFactory->create($folder, $chunk)
                    ->withHeaders()
                    ->withFlags()
                    ->withSize()
                    ->withBodyStructure()
                    ->withoutBody()
                    ->leaveUnread()
                    ->get();
            } catch (EngineException $exception) {
                throw new ImapOperationException('Could not fetch IMAP message headers.', 'IMAP_HEADER_FETCH_FAILED', $exception);
            }

            foreach ($messages as $message) {
                try {
                    $result[] = $this->mapMessage($message);
                } catch (\Throwable $exception) {
                    throw new ImapOperationException('Could not parse IMAP message headers.', 'IMAP_HEADER_PARSE_FAILED', $exception);
                }
            }
        }

        return $result;
    }

    public function fetchFlags(string $path, array $uids): array
    {
        if ([] === $uids) {
            return [];
        }

        $folder = $this->folder($path);
        /** @var array<int, list<string>> $result */
        $result = [];

        foreach (array_chunk($uids, self::FLAG_BATCH_SIZE) as $chunk) {
            try {
                $messages = $this->queryFactory->create($folder, $chunk)
                    ->withFlags()
                    ->withoutHeaders()
                    ->withoutSize()
                    ->withoutBody()
                    ->withoutBodyStructure()
                    ->leaveUnread()
                    ->get();
            } catch (EngineException $exception) {
                throw new ImapOperationException('Could not fetch IMAP message flags.', 'IMAP_FLAG_FETCH_FAILED', $exception);
            }

            foreach ($messages as $message) {
                try {
                    $result[$message->uid()] = array_values(array_map(static fn (string $flag): string => $flag, $message->flags()));
                } catch (\Throwable $exception) {
                    throw new ImapOperationException('Could not parse IMAP message flags.', 'IMAP_FLAG_PARSE_FAILED', $exception);
                }
            }
        }

        return $result;
    }

    public function fetchMessage(string $path, int $uid): RemoteMessage
    {
        $folder = $this->folder($path);

        try {
            $messages = $this->queryFactory->create($folder, [$uid])
                ->withHeaders()
                ->withBody()
                ->leaveUnread()
                ->get();
        } catch (EngineException $exception) {
            throw new ImapOperationException('Could not fetch IMAP message.', 'IMAP_MESSAGE_FETCH_FAILED', $exception);
        }

        $message = $messages->first();

        if (null === $message) {
            throw new ImapOperationException('IMAP message not found.', 'IMAP_MESSAGE_NOT_FOUND');
        }

        try {
            $attachments = [];

            foreach ($message->attachments() as $attachment) {
                $attachments[] = new RemoteAttachment(
                    fileName: $attachment->filename(),
                    mimeType: $attachment->contentType(),
                    contentId: $attachment->contentId(),
                    inline: 'inline' === strtolower((string) $attachment->contentDisposition()),
                    contents: $attachment->contents(),
                );
            }

            return new RemoteMessage(
                text: $message->text(),
                html: $message->html(),
                attachments: $attachments,
            );
        } catch (\Throwable $exception) {
            throw new ImapOperationException('Could not parse IMAP message.', 'IMAP_MESSAGE_PARSE_FAILED', $exception);
        }
    }

    public function getCapabilities(): array
    {
        $this->ensureConnected();

        try {
            return array_values(array_map(
                static fn (mixed $capability): string => strtoupper((string) $capability),
                $this->mailbox->capabilities(),
            ));
        } catch (\Throwable $exception) {
            throw new ImapOperationException('Could not read IMAP capabilities.', 'IMAP_CAPABILITY_FAILED', $exception);
        }
    }

    public function moveUid(string $path, int $uid, string $targetPath): ?int
    {
        $folder = $this->folder($path);

        try {
            $folder->select(true);
            $response = $this->mailbox->connection()->move($targetPath, $uid);
        } catch (EngineException $exception) {
            throw new ImapOperationException('Could not move IMAP message.', 'IMAP_MOVE_FAILED', $exception);
        }

        return $this->parseCopyUid($response);
    }

    public function copyUid(string $path, int $uid, string $targetPath): ?int
    {
        $folder = $this->folder($path);

        try {
            $folder->select(true);
            $response = $this->mailbox->connection()->copy($targetPath, $uid);
        } catch (EngineException $exception) {
            throw new ImapOperationException('Could not copy IMAP message.', 'IMAP_COPY_FAILED', $exception);
        }

        return $this->parseCopyUid($response);
    }

    public function storeFlag(string $path, int $uid, string $flag, bool $add): void
    {
        $canonicalFlags = [
            '\\SEEN' => '\\Seen',
            '\\FLAGGED' => '\\Flagged',
            '\\DELETED' => '\\Deleted',
        ];
        $normalized = strtoupper(trim($flag));

        if (!isset($canonicalFlags[$normalized])) {
            throw new ImapOperationException('Unsupported IMAP flag.', 'IMAP_FLAG_UNSUPPORTED');
        }

        $folder = $this->folder($path);

        try {
            $folder->select(true);
            $this->mailbox->connection()->store([$canonicalFlags[$normalized]], $uid, mode: $add ? '+' : '-');
        } catch (EngineException $exception) {
            throw new ImapOperationException('Could not update IMAP message flags.', 'IMAP_FLAG_UPDATE_FAILED', $exception);
        }
    }

    public function uidExpunge(string $path, int $uid): void
    {
        $this->ensureConnected();
        $connection = $this->mailbox->connection();

        if (!$connection instanceof SafeImapConnection) {
            throw new ImapOperationException('IMAP server does not support UID EXPUNGE.', 'IMAP_UID_EXPUNGE_UNSUPPORTED');
        }

        $folder = $this->folder($path);

        try {
            $folder->select(true);
        } catch (EngineException $exception) {
            throw new ImapOperationException('Could not select IMAP folder.', 'IMAP_FOLDER_SELECT_FAILED', $exception);
        }

        try {
            $connection->uidExpunge($uid);
        } catch (EngineException $exception) {
            throw new ImapOperationException('Could not expunge IMAP message.', 'IMAP_EXPUNGE_FAILED', $exception);
        }
    }

    public function appendMessage(string $path, string $rawMessage, array $flags = []): void
    {
        $this->ensureConnected();

        try {
            $this->mailbox->connection()->append($path, $rawMessage, [] === $flags ? null : $flags);
        } catch (\Throwable $exception) {
            throw new ImapOperationException('Could not append IMAP message.', 'IMAP_APPEND_FAILED', $exception);
        }
    }

    public function close(): void
    {
        $this->mailbox->disconnect();
    }

    private function ensureConnected(): void
    {
        if ($this->mailbox->connected()) {
            return;
        }

        try {
            $this->mailbox->connect();
        } catch (ImapCommandException $exception) {
            throw $this->mapConnectCommandException($exception);
        } catch (EngineConnectionException $exception) {
            throw new ImapConnectionException('Could not connect to the IMAP server.', 'IMAP_CONNECTION_FAILED', $exception);
        } catch (EngineException $exception) {
            throw new ImapConnectionException('Could not connect to the IMAP server.', 'IMAP_CONNECTION_FAILED', $exception);
        }
    }

    private function mapConnectCommandException(ImapCommandException $exception): ImapException
    {
        $command = strtoupper($exception->command()->command());

        if (\in_array($command, ['LOGIN', 'AUTHENTICATE'], true)) {
            return new ImapAuthenticationException('IMAP authentication failed.', 'IMAP_AUTHENTICATION_FAILED', $exception);
        }

        if ('STARTTLS' === $command) {
            return new ImapConnectionException('Could not establish a secure IMAP connection.', 'IMAP_TLS_FAILED', $exception);
        }

        return new ImapConnectionException('Could not connect to the IMAP server.', 'IMAP_CONNECTION_FAILED', $exception);
    }

    private function folder(string $path): FolderInterface
    {
        if (isset($this->folders[$path])) {
            return $this->folders[$path];
        }

        $this->ensureConnected();

        try {
            // Stored local folder names are raw IMAP paths (modified UTF-7).
            // The library re-encodes the lookup argument, so decode it first.
            $folder = $this->mailbox->folders()->find(Str::fromImapUtf7($path));
        } catch (EngineException $exception) {
            throw new ImapOperationException('Could not resolve IMAP folder.', 'IMAP_FOLDER_LOOKUP_FAILED', $exception);
        }

        if (null === $folder) {
            throw new ImapOperationException('IMAP folder not found.', 'IMAP_FOLDER_NOT_FOUND');
        }

        return $this->folders[$path] = $folder;
    }

    private function parseCopyUid(TaggedResponse $response): ?int
    {
        try {
            return MessageResponseParser::getUidFromCopy($response);
        } catch (\Throwable $exception) {
            throw new ImapOperationException('Could not parse IMAP COPYUID response.', 'IMAP_COPYUID_PARSE_FAILED', $exception);
        }
    }

    private function mapMessage(MessageInterface $message): RemoteMessageHeader
    {
        $from = $message->from();
        $replyTo = $message->replyTo();
        $date = $message->date();

        return new RemoteMessageHeader(
            uid: $message->uid(),
            messageId: $this->normalizeMessageId($message->messageId()),
            subject: $this->normalizeSubject($message->subject()),
            fromAddresses: null === $from ? [] : [$this->mapAddress($from)],
            toAddresses: $this->mapAddresses($message->to()),
            ccAddresses: $this->mapAddresses($message->cc()),
            replyToAddresses: null === $replyTo ? [] : [$this->mapAddress($replyTo)],
            inReplyTo: $this->firstMessageId($message->inReplyTo()),
            references: $this->parseReferences($message->header('References')),
            date: null === $date ? null : \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone('UTC')),
            size: $message->size(),
            flags: array_values(array_map(static fn (string $flag): string => $flag, $message->flags())),
            hasAttachments: $message->bodyStructure()?->hasAttachments() ?? false,
        );
    }

    /**
     * @param array<array-key, Address> $addresses
     *
     * @return list<RemoteAddress>
     */
    private function mapAddresses(array $addresses): array
    {
        return array_values(array_map(fn (Address $address): RemoteAddress => $this->mapAddress($address), $addresses));
    }

    private function mapAddress(Address $address): RemoteAddress
    {
        return new RemoteAddress($address->email(), $address->name());
    }

    private function normalizeSubject(?string $subject): ?string
    {
        if (null === $subject) {
            return null;
        }

        $trimmed = trim($subject);

        return '' === $trimmed ? null : $trimmed;
    }

    private function normalizeMessageId(?string $messageId): ?string
    {
        if (null === $messageId) {
            return null;
        }

        $trimmed = trim($messageId, " \t\n\r\0\x0B<>");

        return '' === $trimmed ? null : $trimmed;
    }

    /**
     * @param array<array-key, string> $messageIds
     */
    private function firstMessageId(array $messageIds): ?string
    {
        foreach ($messageIds as $messageId) {
            $normalized = $this->normalizeMessageId($messageId);

            if (null !== $normalized) {
                return $normalized;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function parseReferences(?IHeader $header): array
    {
        if (null === $header) {
            return [];
        }

        $values = [];

        foreach ($header->getParts() as $part) {
            $value = $part->getValue();

            if (null !== $value && '' !== trim($value)) {
                $values[] = $value;
            }
        }

        if ([] === $values) {
            $raw = $header->getValue();
            $values = null === $raw ? [] : (preg_split('/\s+/', trim($raw)) ?: []);
        }

        $result = [];

        foreach ($values as $id) {
            if (preg_match('/<([^<>]+)>/', $id, $match) > 0) {
                $id = $match[1];
            }

            $normalized = $this->normalizeMessageId($id);

            if (null !== $normalized && !\in_array($normalized, $result, true)) {
                $result[] = $normalized;
            }
        }

        return $result;
    }
}
