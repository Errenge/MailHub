<?php

declare(strict_types=1);

namespace App\Service\Imap;

use DirectoryTree\ImapEngine\Connection\ConnectionInterface;
use DirectoryTree\ImapEngine\Connection\Loggers\EchoLogger;
use DirectoryTree\ImapEngine\Connection\Loggers\FileLogger;
use DirectoryTree\ImapEngine\Connection\Loggers\LoggerInterface;
use DirectoryTree\ImapEngine\Connection\Streams\ImapStream;
use DirectoryTree\ImapEngine\Mailbox;

/**
 * Mailbox variant whose connection supports targeted UID EXPUNGE.
 */
class MailboxWithUidExpunge extends Mailbox
{
    public function connect(?ConnectionInterface $connection = null): void
    {
        if ($this->connected()) {
            return;
        }

        parent::connect($connection ?? $this->createConnection());
    }

    protected function createConnection(): ConnectionInterface
    {
        $debug = $this->config('debug');
        $logger = match (true) {
            \is_string($debug) && is_subclass_of($debug, LoggerInterface::class) => new $debug(),
            \is_string($debug) && '' !== $debug && !class_exists($debug) => new FileLogger($debug),
            true === $debug => new EchoLogger(),
            default => null,
        };

        return new SafeImapConnection(new ImapStream(), $logger);
    }
}
