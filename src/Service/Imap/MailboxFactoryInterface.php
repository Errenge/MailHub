<?php

declare(strict_types=1);

namespace App\Service\Imap;

use App\Entity\Account;
use DirectoryTree\ImapEngine\MailboxInterface;

interface MailboxFactoryInterface
{
    /**
     * @param string $credential Password or OAuth2 access token, depending on the account auth type
     */
    public function create(Account $account, #[\SensitiveParameter] string $credential): MailboxInterface;
}
