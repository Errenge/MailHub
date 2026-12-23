<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\CreateUserCommand;
use App\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class CreateUserCommandTest extends KernelTestCase
{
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

    public function testCreatesAdminUserWithHashedPassword(): void
    {
        $tester = $this->runCommand(['admin@example.com', 'correct-horse-battery', 'correct-horse-battery']);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Admin user "admin@example.com" created.', $tester->getDisplay());
        self::assertStringNotContainsString('correct-horse-battery', $tester->getDisplay());

        $user = $this->users->findOneByEmail('admin@example.com');
        self::assertNotNull($user);
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $user->getRoles());
        self::assertStringNotContainsString('correct-horse-battery', (string) $user->getPassword());
        self::assertTrue($this->passwordHasher->isPasswordValid($user, 'correct-horse-battery'));
    }

    public function testRejectsSecondUser(): void
    {
        $this->assertSame(0, $this->runCommand(['first@example.com', 'correct-horse-battery', 'correct-horse-battery'])->getStatusCode());
        $this->entityManager->clear();

        $tester = $this->runCommand(['second@example.com', 'correct-horse-battery', 'correct-horse-battery']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('An admin user already exists.', $tester->getDisplay());
        self::assertNull($this->users->findOneByEmail('second@example.com'));
    }

    public function testRejectsMismatchedPasswords(): void
    {
        $tester = $this->runCommand(['admin@example.com', 'correct-horse-battery', 'different-password']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Passwords do not match.', $tester->getDisplay());
        self::assertSame([], $this->users->findAll());
    }

    public function testRejectsShortPassword(): void
    {
        $tester = $this->runCommand(['admin@example.com', 'short', 'short']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Password must be at least 12 characters long.', $tester->getDisplay());
    }

    public function testRejectsInvalidEmail(): void
    {
        $tester = $this->runCommand(['not-an-email', 'correct-horse-battery', 'correct-horse-battery']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Email address is invalid.', $tester->getDisplay());
    }

    public function testAbortsWhenInputIsMissing(): void
    {
        $tester = $this->runCommand([]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Input aborted.', $tester->getDisplay());
    }

    /**
     * @param list<string> $inputs
     */
    private function runCommand(array $inputs): CommandTester
    {
        $command = new CreateUserCommand($this->users, $this->entityManager, $this->passwordHasher);
        $tester = new CommandTester($command);
        $tester->setInputs($inputs);
        $tester->execute([]);

        return $tester;
    }
}
