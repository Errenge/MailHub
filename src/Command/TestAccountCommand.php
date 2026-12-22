<?php

declare(strict_types=1);

namespace App\Command;

use App\Enum\AccountStatus;
use App\Repository\AccountRepository;
use App\Service\Imap\Exception\ImapException;
use App\Service\Imap\MailboxClientInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:account:test',
    description: 'Test the IMAP connection for an account',
)]
final class TestAccountCommand extends Command
{
    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly MailboxClientInterface $mailboxClient,
        private readonly EntityManagerInterface $entityManager,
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
            $folders = $this->mailboxClient->listFolders($account);
        } catch (ImapException $exception) {
            $account->setStatus(AccountStatus::Error);
            $account->setLastSyncError($exception->getErrorCode());
            $this->entityManager->flush();

            $io->error(\sprintf('%s [%s]', $exception->getMessage(), $exception->getErrorCode()));

            return Command::FAILURE;
        }

        $account->setStatus(AccountStatus::Connected);
        $account->setLastSyncError(null);
        $this->entityManager->flush();

        $io->success(\sprintf('Connection successful for "%s". Found %d folder(s).', $account->getName(), \count($folders)));

        $rows = [];

        foreach ($folders as $folder) {
            $rows[] = [
                $folder->path,
                $folder->delimiter,
                [] === $folder->flags ? '-' : implode(', ', $folder->flags),
            ];
        }

        if ([] !== $rows) {
            $io->table(['Folder', 'Delimiter', 'Flags'], $rows);
        }

        return Command::SUCCESS;
    }
}
