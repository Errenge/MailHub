<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Account;
use App\Service\Imap\MailboxFactoryInterface;
use DirectoryTree\ImapEngine\MailboxInterface;

final class FakeMailboxFactory implements MailboxFactoryInterface
{
    public ?Account $lastAccount = null;
    public ?string $lastPassword = null;

    public function __construct(
        private readonly MailboxInterface $mailbox,
    ) {
    }

    public function create(Account $account, #[\SensitiveParameter] string $credential): MailboxInterface
    {
        $this->lastAccount = $account;
        $this->lastPassword = $credential;

        return $this->mailbox;
    }
}
