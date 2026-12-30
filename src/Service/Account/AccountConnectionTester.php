<?php

declare(strict_types=1);

namespace App\Service\Account;

use App\Entity\Account;
use App\Enum\AccountStatus;
use App\Service\Imap\Exception\ImapException;
use App\Service\Imap\MailboxClientInterface;
use App\Service\Imap\RemoteFolder;
use App\Service\OAuth\Exception\OAuthReconnectRequiredException;
use Doctrine\ORM\EntityManagerInterface;

final readonly class AccountConnectionTester
{
    public function __construct(
        private MailboxClientInterface $mailboxClient,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Tests the IMAP connection and persists the resulting status.
     *
     * @return list<RemoteFolder>
     *
     * @throws ImapException
     */
    public function test(Account $account): array
    {
        try {
            $folders = $this->mailboxClient->listFolders($account);
        } catch (ImapException $exception) {
            $account->setStatus(
                OAuthReconnectRequiredException::ERROR_CODE === $exception->getErrorCode()
                    ? AccountStatus::Disconnected
                    : AccountStatus::Error,
            );
            $account->setLastSyncError($exception->getErrorCode());
            $this->entityManager->flush();

            throw $exception;
        }

        $account->setStatus(AccountStatus::Connected);
        $account->setLastSyncError(null);
        $this->entityManager->flush();

        return $folders;
    }
}
