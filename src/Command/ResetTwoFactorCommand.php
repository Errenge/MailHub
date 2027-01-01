<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\UserRepository;
use App\Security\TwoFactorService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:user:2fa:reset',
    description: 'Reset two-factor authentication for an existing MailHub user',
)]
final class ResetTwoFactorCommand extends Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly TwoFactorService $twoFactor,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'Email address of the user');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = $input->getArgument('email');

        if (!\is_string($email) || '' === trim($email)) {
            $io->error('Please provide an email address.');

            return Command::FAILURE;
        }

        $user = $this->users->findOneByEmail($email);

        if (null === $user) {
            $io->error('User not found.');

            return Command::FAILURE;
        }

        $this->twoFactor->reset($user);
        $io->success(\sprintf('Two-factor authentication reset for "%s". Set it up again on the next login.', $user->getEmail()));

        return Command::SUCCESS;
    }
}
