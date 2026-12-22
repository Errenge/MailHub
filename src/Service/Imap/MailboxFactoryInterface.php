<?php

declare(strict_types=1);

namespace App\Service\Imap;

use App\Entity\Account;
use DirectoryTree\ImapEngine\MailboxInterface;

interface MailboxFactoryInterface
{
    public function create(Account $account, #[\SensitiveParameter] string $password): MailboxInterface;
}
