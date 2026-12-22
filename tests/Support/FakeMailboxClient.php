<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Account;
use App\Service\Imap\Exception\ImapException;
use App\Service\Imap\MailboxClientInterface;
use App\Service\Imap\RemoteFolder;

final class FakeMailboxClient implements MailboxClientInterface
{
    /**
     * @param list<RemoteFolder> $folders
     */
    public function __construct(
        private readonly array $folders = [],
        private readonly ?ImapException $exception = null,
    ) {
    }

    public function listFolders(Account $account): array
    {
        if (null !== $this->exception) {
            throw $this->exception;
        }

        return $this->folders;
    }
}
