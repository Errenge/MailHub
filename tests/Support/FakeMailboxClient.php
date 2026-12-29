<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Account;
use App\Service\Imap\Exception\ImapException;
use App\Service\Imap\MailboxClientInterface;
use App\Service\Imap\MailboxSessionInterface;
use App\Service\Imap\RemoteFolder;

final class FakeMailboxClient implements MailboxClientInterface
{
    public int $openSessionCalls = 0;

    /**
     * @param list<RemoteFolder> $folders
     */
    public function __construct(
        private readonly array $folders = [],
        private readonly ?ImapException $exception = null,
        private readonly ?MailboxSessionInterface $session = null,
    ) {
    }

    public function listFolders(Account $account): array
    {
        if (null !== $this->exception) {
            throw $this->exception;
        }

        return $this->folders;
    }

    public function openSession(Account $account): MailboxSessionInterface
    {
        ++$this->openSessionCalls;

        if (null !== $this->exception) {
            throw $this->exception;
        }

        if (null === $this->session) {
            throw new \LogicException('No fake mailbox session configured.');
        }

        return $this->session;
    }
}
