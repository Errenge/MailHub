<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(
    name: 'app:user:create',
    description: 'Create the admin user for MailHub',
)]
final class CreateUserCommand extends Command
{
    private const MIN_PASSWORD_LENGTH = 12;

    public function __construct(
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($this->users->hasAnyUser()) {
            $io->error('An admin user already exists.');

            return Command::FAILURE;
        }

        try {
            $email = $io->ask('Email address');
            $password = $io->askHidden('Password (min. 12 characters)');
            $confirmation = $io->askHidden('Confirm password');

            if (!\is_string($email) || '' === trim($email) || !\is_string($password) || !\is_string($confirmation)) {
                throw new \InvalidArgumentException('Email and password must not be empty.');
            }

            if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
                throw new \InvalidArgumentException(\sprintf('Password must be at least %d characters long.', self::MIN_PASSWORD_LENGTH));
            }

            if ($password !== $confirmation) {
                throw new \InvalidArgumentException('Passwords do not match.');
            }

            $user = new User($email);
            $user->setPasswordHash($this->passwordHasher->hashPassword($user, $password));

            $this->entityManager->persist($user);
            $this->entityManager->flush();

            $io->success(\sprintf('Admin user "%s" created.', $user->getEmail()));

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
