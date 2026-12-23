<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(
    name: 'app:user:reset-password',
    description: 'Reset the password of an existing MailHub user',
)]
final class ResetUserPasswordCommand extends Command
{
    private const MIN_PASSWORD_LENGTH = 12;

    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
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

        try {
            $password = $io->askHidden('New password (min. 12 characters)');
            $confirmation = $io->askHidden('Confirm new password');

            if (!\is_string($password) || !\is_string($confirmation)) {
                throw new \InvalidArgumentException('Password must not be empty.');
            }

            if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
                throw new \InvalidArgumentException(\sprintf('Password must be at least %d characters long.', self::MIN_PASSWORD_LENGTH));
            }

            if ($password !== $confirmation) {
                throw new \InvalidArgumentException('Passwords do not match.');
            }

            $user->setPasswordHash($this->passwordHasher->hashPassword($user, $password));
            $this->entityManager->flush();

            $io->success(\sprintf('Password updated for "%s".', $user->getEmail()));

            return Command::SUCCESS;
        } catch (MissingInputException) {
            $io->error('Input aborted.');

            return Command::FAILURE;
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }
}
