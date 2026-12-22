<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\SyncAccountMessage;
use App\Repository\AccountRepository;
use App\Service\Sync\AccountSyncRunner;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class SyncAccountMessageHandler
{
    public function __construct(
        private AccountRepository $accounts,
        private AccountSyncRunner $runner,
    ) {
    }

    public function __invoke(SyncAccountMessage $message): void
    {
        $account = $this->accounts->findOneById($message->accountId);

        if (null === $account) {
            return;
        }

        $this->runner->run($account);
    }
}
