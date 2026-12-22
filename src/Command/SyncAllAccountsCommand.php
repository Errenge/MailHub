<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\AccountRepository;
use App\Service\Imap\Exception\ImapException;
use App\Service\Sync\AccountSyncRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:sync:run',
    description: 'Synchronize all configured accounts',
)]
final class SyncAllAccountsCommand extends Command
{
    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly AccountSyncRunner $syncRunner,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $accounts = $this->accounts->findAllOrderedByName();

        if ([] === $accounts) {
            $io->writeln('No accounts configured.');

            return Command::SUCCESS;
        }

        $failed = 0;

        foreach ($accounts as $account) {
            try {
                $synced = $this->syncRunner->run($account);
            } catch (ImapException $exception) {
                ++$failed;
                $io->error(\sprintf('Sync failed for "%s": %s [%s]', $account->getName(), $exception->getMessage(), $exception->getErrorCode()));
                continue;
            }

            if (!$synced) {
                $io->warning(\sprintf('Sync for "%s" is already running; skipped.', $account->getName()));
                continue;
            }

            $io->writeln(\sprintf('Synced "%s".', $account->getName()));
        }

        return 0 === $failed ? Command::SUCCESS : Command::FAILURE;
    }
}
