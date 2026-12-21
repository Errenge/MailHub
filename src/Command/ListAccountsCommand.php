<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\AccountRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:account:list',
    description: 'List configured email accounts without secrets',
)]
final class ListAccountsCommand extends Command
{
    public function __construct(
        private readonly AccountRepository $accounts,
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

        $rows = [];

        foreach ($accounts as $account) {
            $rows[] = [
                $account->getId()->toRfc4122(),
                $account->getName(),
                $account->getEmailAddress(),
                $account->getProvider()->value,
                \sprintf('%s:%d', $account->getImapHost(), $account->getImapPort()),
                \sprintf('%s:%d', $account->getSmtpHost(), $account->getSmtpPort()),
                $account->getStatus()->value,
                $account->getLastSyncedAt()?->format(\DATE_ATOM) ?? '-',
            ];
        }

        $io->table(
            ['ID', 'Name', 'Email', 'Provider', 'IMAP', 'SMTP', 'Status', 'Last synced'],
            $rows,
        );

        return Command::SUCCESS;
    }
}
