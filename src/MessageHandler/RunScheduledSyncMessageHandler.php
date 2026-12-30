<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Enum\AccountStatus;
use App\Enum\AuthType;
use App\Message\RunScheduledSyncMessage;
use App\Message\SyncAccountMessage;
use App\Repository\AccountRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class RunScheduledSyncMessageHandler
{
    public function __construct(
        private AccountRepository $accounts,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(RunScheduledSyncMessage $message): void
    {
        foreach ($this->accounts->findAllOrderedByName() as $account) {
            if (
                AuthType::OAuth2 === $account->getAuthType()
                && AccountStatus::Disconnected === $account->getStatus()
                && !$account->hasOAuthTokens()
            ) {
                continue;
            }

            $this->messageBus->dispatch(new SyncAccountMessage($account->getId()->toRfc4122()));
        }
    }
}
