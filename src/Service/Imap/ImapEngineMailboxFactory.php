<?php

declare(strict_types=1);

namespace App\Service\Imap;

use App\Entity\Account;
use App\Enum\AuthType;
use App\Enum\TlsMode;
use DirectoryTree\ImapEngine\MailboxInterface;

final readonly class ImapEngineMailboxFactory implements MailboxFactoryInterface
{
    public function __construct(
        private int $timeoutSeconds = 15,
    ) {
        if ($timeoutSeconds < 1) {
            throw new \InvalidArgumentException('Timeout must be at least 1 second.');
        }
    }

    public function create(Account $account, #[\SensitiveParameter] string $credential): MailboxInterface
    {
        return new MailboxWithUidExpunge([
            'host' => $account->getImapHost(),
            'port' => $account->getImapPort(),
            'encryption' => match ($account->getImapTlsMode()) {
                TlsMode::Implicit => 'ssl',
                TlsMode::Starttls => 'starttls',
            },
            'validate_cert' => true,
            'timeout' => $this->timeoutSeconds,
            'debug' => false,
            'username' => $account->getEmailAddress(),
            'password' => $credential,
            'authentication' => AuthType::OAuth2 === $account->getAuthType() ? 'oauth' : 'plain',
        ]);
    }
}
