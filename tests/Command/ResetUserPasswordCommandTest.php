<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ResetUserPasswordCommand;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class ResetUserPasswordCommandTest extends KernelTestCase
{
    private const NEW_PASSWORD = 'new-correct-horse-battery';

    private EntityManagerInterface $entityManager;
    private UserRepository $users;
    private UserPasswordHasherInterface $passwordHasher;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->users = $container->get(UserRepository::class);
        $this->passwordHasher = $container->get(UserPasswordHasherInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->connection->executeStatement('DELETE FROM app_user');
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM app_user');
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testResetsPasswordForExistingUser(): void
    {
        $this->createUser('admin@example.com', 'old-correct-horse-battery');

        $tester = $this->runCommand(['email' => 'admin@example.com'], [self::NEW_PASSWORD, self::NEW_PASSWORD]);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Password updated for "admin@example.com".', $tester->getDisplay());
        self::assertStringNotContainsString(self::NEW_PASSWORD, $tester->getDisplay());

        $this->entityManager->clear();
        $user = $this->users->findOneByEmail('admin@example.com');
        self::assertNotNull($user);
        self::assertTrue($this->passwordHasher->isPasswordValid($user, self::NEW_PASSWORD));
        self::assertFalse($this->passwordHasher->isPasswordValid($user, 'old-correct-horse-battery'));
    }

    public function testRejectsUnknownEmail(): void
    {
        $tester = $this->runCommand(['email' => 'unknown@example.com'], []);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('User not found.', $tester->getDisplay());
    }

    public function testRejectsEmptyEmail(): void
    {
        $tester = $this->runCommand(['email' => '   '], []);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Please provide an email address.', $tester->getDisplay());
    }

    public function testRejectsMismatchedPasswords(): void
    {
        $this->createUser('admin@example.com', 'old-correct-horse-battery');

        $tester = $this->runCommand(['email' => 'admin@example.com'], [self::NEW_PASSWORD, 'different-password']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Passwords do not match.', $tester->getDisplay());
    }

    public function testRejectsShortPassword(): void
    {
        $this->createUser('admin@example.com', 'old-correct-horse-battery');

        $tester = $this->runCommand(['email' => 'admin@example.com'], ['short', 'short']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Password must be at least 12 characters long.', $tester->getDisplay());
    }

    public function testAbortsWhenInputIsMissing(): void
    {
        $this->createUser('admin@example.com', 'old-correct-horse-battery');

        $tester = $this->runCommand(['email' => 'admin@example.com'], []);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Password must not be empty.', $tester->getDisplay());
    }

    private function createUser(string $email, string $password): User
    {
        $user = new User($email);
        $user->setPasswordHash($this->passwordHasher->hashPassword($user, $password));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string>         $inputs
     */
    private function runCommand(array $arguments, array $inputs): CommandTester
    {
        $command = new ResetUserPasswordCommand($this->users, $this->entityManager, $this->passwordHasher);
        $tester = new CommandTester($command);
        $tester->setInputs($inputs);
        $tester->execute($arguments);

        return $tester;
    }
}
