<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\AccountRepository;
use App\Service\Imap\Exception\ImapException;
use App\Service\Sync\AccountSyncRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:sync:account',
    description: 'Synchronize folders and message headers for one account',
)]
final class SyncAccountCommand extends Command
{
    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly AccountSyncRunner $syncRunner,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::REQUIRED, 'Account UUID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $id = $input->getArgument('id');

        if (!\is_string($id) || '' === trim($id)) {
            $io->error('Please provide an account UUID.');

            return Command::FAILURE;
        }

        $account = $this->accounts->findOneById(trim($id));

        if (null === $account) {
            $io->error('Account not found.');

            return Command::FAILURE;
        }

        try {
            $synced = $this->syncRunner->run($account);
        } catch (ImapException $exception) {
            $io->error(\sprintf('%s [%s]', $exception->getMessage(), $exception->getErrorCode()));

            return Command::FAILURE;
        }

        if (!$synced) {
            $io->warning(\sprintf('Sync for "%s" is already running; skipped.', $account->getName()));

            return Command::SUCCESS;
        }

        $io->success(\sprintf('Sync completed for "%s".', $account->getName()));

        return Command::SUCCESS;
    }
}
