<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\AddAccountCommand;
use App\Command\ListAccountsCommand;
use App\Command\RemoveAccountCommand;
use App\Entity\Account;
use App\Enum\AccountStatus;
use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use App\Repository\AccountRepository;
use App\Service\Account\AccountService;
use App\Service\Crypto\EncryptionService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class AccountCommandsTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private AccountRepository $accounts;
    private AccountService $accountService;
    private EncryptionService $encryption;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->accounts = $container->get(AccountRepository::class);
        $this->accountService = $container->get(AccountService::class);
        $this->encryption = $container->get(EncryptionService::class);
        $this->connection = $container->get(Connection::class);
        $this->connection->executeStatement('DELETE FROM account');
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM account');
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testAddGmxAccountEncryptsPassword(): void
    {
        $tester = $this->runInteractiveCommand(
            new AddAccountCommand($this->entityManager, $this->encryption),
            ['Work GMX', 'user@gmx.de', 'gmx', 'super-secret-password'],
        );

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        self::assertStringContainsString('created', $tester->getDisplay());
        self::assertStringNotContainsString('super-secret-password', $tester->getDisplay());

        $accounts = $this->accounts->findAllOrderedByName();
        self::assertCount(1, $accounts);
        $account = $accounts[0];
        self::assertSame('Work GMX', $account->getName());
        self::assertSame('user@gmx.de', $account->getEmailAddress());
        self::assertSame(MailProvider::Gmx, $account->getProvider());
        self::assertSame('imap.gmx.net', $account->getImapHost());
        self::assertSame(993, $account->getImapPort());
        self::assertSame(TlsMode::Implicit, $account->getImapTlsMode());
        self::assertSame('mail.gmx.net', $account->getSmtpHost());
        self::assertSame(587, $account->getSmtpPort());
        self::assertSame(TlsMode::Starttls, $account->getSmtpTlsMode());
        self::assertSame(AuthType::Password, $account->getAuthType());
        self::assertSame(AccountStatus::Disconnected, $account->getStatus());

        $encrypted = $account->getEncryptedPassword();
        self::assertNotNull($encrypted);
        self::assertNotSame('super-secret-password', $encrypted);
        self::assertSame('super-secret-password', $this->encryption->decrypt($encrypted));

        $rawValue = $this->connection->fetchOne('SELECT encrypted_password FROM account WHERE id = :id', [
            'id' => $account->getId()->toRfc4122(),
        ]);
        self::assertIsString($rawValue);
        self::assertStringNotContainsString('super-secret-password', $rawValue);
        self::assertSame($encrypted, $rawValue);
    }

    public function testAddRejectsOutlookProviderAndPointsToWebUi(): void
    {
        $tester = $this->runInteractiveCommand(
            new AddAccountCommand($this->entityManager, $this->encryption),
            ['Outlook Mail', 'user@outlook.com', 'outlook', 'secret-password'],
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Outlook/Microsoft 365 requires OAuth2', $tester->getDisplay());
        self::assertStringContainsString('web UI', $tester->getDisplay());
        self::assertCount(0, $this->accounts->findAllOrderedByName());
    }

    public function testAddCustomAccountStoresConnectionSettings(): void
    {
        $tester = $this->runInteractiveCommand(
            new AddAccountCommand($this->entityManager, $this->encryption),
            [
                'Custom Mail',
                'user@example.com',
                'custom',
                'imap.example.com',
                '993',
                'implicit',
                'smtp.example.com',
                '587',
                'starttls',
                'custom-secret',
            ],
        );

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());

        $account = $this->accounts->findAllOrderedByName()[0];
        self::assertSame(MailProvider::Custom, $account->getProvider());
        self::assertSame('imap.example.com', $account->getImapHost());
        self::assertSame(993, $account->getImapPort());
        self::assertSame(TlsMode::Implicit, $account->getImapTlsMode());
        self::assertSame('smtp.example.com', $account->getSmtpHost());
        self::assertSame(587, $account->getSmtpPort());
        self::assertSame(TlsMode::Starttls, $account->getSmtpTlsMode());
        self::assertNotNull($account->getEncryptedPassword());
        self::assertSame('custom-secret', $this->encryption->decrypt($account->getEncryptedPassword()));
    }

    public function testAddRejectsInvalidEmailAddress(): void
    {
        $tester = $this->runInteractiveCommand(
            new AddAccountCommand($this->entityManager, $this->encryption),
            ['Bad Mail', 'not-an-email', 'gmx', 'secret-password'],
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Email address is invalid.', $tester->getDisplay());
        self::assertSame([], $this->accounts->findAllOrderedByName());
    }

    public function testAddRejectsInvalidPortForCustomProvider(): void
    {
        $tester = $this->runInteractiveCommand(
            new AddAccountCommand($this->entityManager, $this->encryption),
            [
                'Custom Mail',
                'user@example.com',
                'custom',
                'imap.example.com',
                '70000',
                'implicit',
                'smtp.example.com',
                '587',
                'starttls',
                'secret-password',
            ],
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('IMAP port must be between 1 and 65535.', $tester->getDisplay());
        self::assertSame([], $this->accounts->findAllOrderedByName());
    }

    public function testAddRejectsEmptyName(): void
    {
        $tester = $this->runInteractiveCommand(
            new AddAccountCommand($this->entityManager, $this->encryption),
            ['   ', 'user@example.com', 'gmx', 'secret-password'],
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Account name must not be empty.', $tester->getDisplay());
        self::assertSame([], $this->accounts->findAllOrderedByName());
    }

    public function testAddRejectsEmptyPassword(): void
    {
        $tester = $this->runInteractiveCommand(
            new AddAccountCommand($this->entityManager, $this->encryption),
            ['Name', 'user@example.com', 'gmx', ''],
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Password must not be empty.', $tester->getDisplay());
        self::assertSame([], $this->accounts->findAllOrderedByName());
    }

    public function testAddRejectsNonNumericPort(): void
    {
        $tester = $this->runInteractiveCommand(
            new AddAccountCommand($this->entityManager, $this->encryption),
            ['Custom Mail', 'user@example.com', 'custom', 'imap.example.com', 'abc'],
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('IMAP port must be a number.', $tester->getDisplay());
        self::assertSame([], $this->accounts->findAllOrderedByName());
    }

    public function testAddRejectsEmptyHost(): void
    {
        $tester = $this->runInteractiveCommand(
            new AddAccountCommand($this->entityManager, $this->encryption),
            ['Custom Mail', 'user@example.com', 'custom', '   '],
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('IMAP host must not be empty.', $tester->getDisplay());
        self::assertSame([], $this->accounts->findAllOrderedByName());
    }

    public function testAddRejectsHostWithWhitespace(): void
    {
        $tester = $this->runInteractiveCommand(
            new AddAccountCommand($this->entityManager, $this->encryption),
            [
                'Custom Mail',
                'user@example.com',
                'custom',
                'imap example.com',
                '993',
                'implicit',
                'smtp.example.com',
                '587',
                'starttls',
                'secret-password',
            ],
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('IMAP host is invalid.', $tester->getDisplay());
        self::assertSame([], $this->accounts->findAllOrderedByName());
    }

    public function testAddRepromptsOnInvalidTlsChoice(): void
    {
        $tester = $this->runInteractiveCommand(
            new AddAccountCommand($this->entityManager, $this->encryption),
            [
                'Custom Mail',
                'user@example.com',
                'custom',
                'imap.example.com',
                '993',
                'invalid',
                'implicit',
                'smtp.example.com',
                '587',
                'starttls',
                'secret-password',
            ],
        );

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $account = $this->accounts->findAllOrderedByName()[0];
        self::assertSame(TlsMode::Implicit, $account->getImapTlsMode());
    }

    public function testAddAbortsWhenInputIsMissing(): void
    {
        $tester = $this->runInteractiveCommand(
            new AddAccountCommand($this->entityManager, $this->encryption),
            [],
        );

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Input aborted.', $tester->getDisplay());
        self::assertSame([], $this->accounts->findAllOrderedByName());
    }

    public function testListOrdersAccountsByNameThenId(): void
    {
        $alphaFirst = $this->createAccount('Alpha Mail', 'alpha1@example.com');
        $zeta = $this->createAccount('Zeta Mail', 'zeta@example.com');
        $alphaSecond = $this->createAccount('Alpha Mail', 'alpha2@example.com');
        $this->entityManager->persist($zeta);
        $this->entityManager->persist($alphaFirst);
        $this->entityManager->persist($alphaSecond);
        $this->entityManager->flush();

        $accounts = $this->accounts->findAllOrderedByName();

        self::assertSame(['Alpha Mail', 'Alpha Mail', 'Zeta Mail'], array_map(
            static fn (Account $account): string => $account->getName(),
            $accounts,
        ));
        self::assertLessThan(0, strcmp($accounts[0]->getId()->toRfc4122(), $accounts[1]->getId()->toRfc4122()));
    }

    public function testListShowsAccountsWithoutSecrets(): void
    {
        $account = $this->createAccount();
        $encrypted = $this->encryption->encrypt('listed-secret');
        $account->setEncryptedPassword($encrypted);
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        $tester = $this->runCommand(new ListAccountsCommand($this->accounts));
        $display = $tester->getDisplay();

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString($account->getId()->toRfc4122(), $display);
        self::assertStringContainsString('Listed Mail', $display);
        self::assertStringContainsString('listed@example.com', $display);
        self::assertStringContainsString('gmx', $display);
        self::assertStringContainsString('disconnected', $display);
        self::assertStringNotContainsString('listed-secret', $display);
        self::assertStringNotContainsString($encrypted, $display);
    }

    public function testListWithoutAccounts(): void
    {
        $tester = $this->runCommand(new ListAccountsCommand($this->accounts));

        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('No accounts configured.', $tester->getDisplay());
    }

    public function testRemoveRequiresConfirmation(): void
    {
        $account = $this->createAccount();
        $this->entityManager->persist($account);
        $this->entityManager->flush();
        $id = $account->getId()->toRfc4122();

        $withoutConfirm = $this->runCommand(new RemoveAccountCommand($this->accounts, $this->accountService), ['id' => $id]);
        self::assertSame(Command::FAILURE, $withoutConfirm->getStatusCode());
        self::assertStringContainsString('Use --confirm to remove the account.', $withoutConfirm->getDisplay());
        self::assertNotNull($this->accounts->findOneById($id));

        $withConfirm = $this->runCommand(
            new RemoveAccountCommand($this->accounts, $this->accountService),
            ['id' => $id, '--confirm' => true],
        );
        self::assertSame(0, $withConfirm->getStatusCode(), $withConfirm->getDisplay());
        self::assertStringContainsString('removed', $withConfirm->getDisplay());
        self::assertNull($this->accounts->findOneById($id));
    }

    public function testRemoveRejectsUnknownOrInvalidId(): void
    {
        $command = new RemoveAccountCommand($this->accounts, $this->accountService);

        $unknown = $this->runCommand($command, ['id' => '01900000-0000-7000-8000-000000000000', '--confirm' => true]);
        self::assertSame(Command::FAILURE, $unknown->getStatusCode());
        self::assertStringContainsString('Account not found.', $unknown->getDisplay());

        $invalid = $this->runCommand($command, ['id' => 'not-a-uuid', '--confirm' => true]);
        self::assertSame(Command::FAILURE, $invalid->getStatusCode());
        self::assertStringContainsString('Account not found.', $invalid->getDisplay());

        $empty = $this->runCommand($command, ['id' => '   ']);
        self::assertSame(Command::FAILURE, $empty->getStatusCode());
        self::assertStringContainsString('Please provide an account UUID.', $empty->getDisplay());
    }

    /**
     * @param list<string> $inputs
     */
    private function runInteractiveCommand(Command $command, array $inputs): CommandTester
    {
        $tester = new CommandTester($command);
        $tester->setInputs($inputs);
        $tester->execute([]);

        return $tester;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function runCommand(Command $command, array $arguments = []): CommandTester
    {
        $tester = new CommandTester($command);
        $tester->execute($arguments);

        return $tester;
    }

    private function createAccount(string $name = 'Listed Mail', string $emailAddress = 'listed@example.com'): Account
    {
        return new Account(
            name: $name,
            emailAddress: $emailAddress,
            provider: MailProvider::Gmx,
            imapHost: 'imap.gmx.net',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmx.net',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
    }
}
