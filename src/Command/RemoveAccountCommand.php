<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\AccountRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:account:remove',
    description: 'Remove an email account and its local data',
)]
final class RemoveAccountCommand extends Command
{
    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('id', InputArgument::REQUIRED, 'Account UUID')
            ->addOption('confirm', null, InputOption::VALUE_NONE, 'Confirm account removal');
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

        if (true !== $input->getOption('confirm')) {
            $io->error('Use --confirm to remove the account.');

            return Command::FAILURE;
        }

        $this->entityManager->remove($account);
        $this->entityManager->flush();

        $io->success(\sprintf('Account "%s" removed.', $account->getName()));

        return Command::SUCCESS;
    }
}
