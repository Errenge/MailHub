<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\ResetTwoFactorCommand;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\TwoFactorService;
use App\Service\Crypto\EncryptionService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ResetTwoFactorCommandTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private UserRepository $users;
    private TwoFactorService $twoFactor;
    private EncryptionService $encryption;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->users = $container->get(UserRepository::class);
        $this->twoFactor = $container->get(TwoFactorService::class);
        $this->encryption = $container->get(EncryptionService::class);
        $this->connection = $container->get(Connection::class);
        $this->connection->executeStatement('DELETE FROM app_user');
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM app_user');
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testResetsTwoFactorForExistingUser(): void
    {
        $secret = 'JBSWY3DPEHPK3PXP';
        $user = new User('admin@example.com', 'hash');
        $user->setEncryptedTotpSecret($this->encryption->encrypt($secret));
        $user->setDecryptedTotpSecret($secret);
        $user->enableTwoFactor(new \DateTimeImmutable(), [password_hash('BACKUPCODE1', \PASSWORD_BCRYPT, ['cost' => 4])]);
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $tester = $this->runCommand('admin@example.com');

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('Two-factor authentication reset for "admin@example.com".', $tester->getDisplay());
        self::assertStringNotContainsString($secret, $tester->getDisplay());

        $this->entityManager->clear();
        $reloaded = $this->users->findOneByEmail('admin@example.com');
        self::assertNotNull($reloaded);
        self::assertFalse($reloaded->isTwoFactorEnabled());
        self::assertNull($reloaded->getEncryptedTotpSecret());
        self::assertNull($reloaded->getDecryptedTotpSecret());
        self::assertNull($reloaded->getTwoFactorEnabledAt());
        self::assertFalse($reloaded->hasBackupCodes());

        $rawSecret = $this->connection->fetchOne(
            'SELECT encrypted_totp_secret FROM app_user WHERE id = :id',
            ['id' => $reloaded->getId()->toRfc4122()],
        );
        self::assertNull($rawSecret);
    }

    public function testRejectsUnknownEmail(): void
    {
        $tester = $this->runCommand('unknown@example.com');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('User not found.', $tester->getDisplay());
    }

    public function testRejectsEmptyEmail(): void
    {
        $tester = $this->runCommand('   ');

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Please provide an email address.', $tester->getDisplay());
    }

    private function runCommand(string $email): CommandTester
    {
        $command = new ResetTwoFactorCommand($this->users, $this->twoFactor);
        $tester = new CommandTester($command);
        $tester->execute(['email' => $email]);

        return $tester;
    }
}
