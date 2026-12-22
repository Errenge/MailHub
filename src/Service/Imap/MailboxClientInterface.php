<?php

declare(strict_types=1);

namespace App\Service\Imap;

use App\Entity\Account;
use App\Service\Imap\Exception\ImapException;

interface MailboxClientInterface
{
    /**
     * Connects and authenticates, then returns all remote folders.
     *
     * @return list<RemoteFolder>
     *
     * @throws ImapException
     */
    public function listFolders(Account $account): array;

    /**
     * Opens a mailbox session; the caller is responsible for calling close().
     *
     * @throws ImapException
     */
    public function openSession(Account $account): MailboxSessionInterface;
}
