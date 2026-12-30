<?php

declare(strict_types=1);

namespace App\Tests\MessageHandler;

use App\Entity\Account;
use App\Enum\AccountStatus;
use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use App\Message\RunScheduledSyncMessage;
use App\Message\SyncAccountMessage;
use App\MessageHandler\RunScheduledSyncMessageHandler;
use App\Repository\AccountRepository;
use App\Service\Crypto\EncryptionService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class RunScheduledSyncMessageHandlerTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private AccountRepository $accounts;
    private EncryptionService $encryption;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->accounts = $container->get(AccountRepository::class);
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

    public function testDispatchesSyncMessageForEveryAccount(): void
    {
        $first = $this->createPersistedAccount('First Mail', 'first@example.com');
        $second = $this->createPersistedAccount('Second Mail', 'second@example.com');
        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::exactly(2))
            ->method('dispatch')
            ->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
                $dispatched[] = $message;

                return new Envelope($message);
            });

        (new RunScheduledSyncMessageHandler($this->accounts, $bus))(new RunScheduledSyncMessage());

        self::assertCount(2, $dispatched);
        $ids = [];

        foreach ($dispatched as $message) {
            self::assertInstanceOf(SyncAccountMessage::class, $message);
            $ids[] = $message->accountId;
            self::assertStringNotContainsString('scheduled-password', (string) json_encode($message));
        }

        sort($ids);
        $expected = [$first->getId()->toRfc4122(), $second->getId()->toRfc4122()];
        sort($expected);
        self::assertSame($expected, $ids);
    }

    public function testSkipsDisconnectedOAuthAccountsWithoutTokens(): void
    {
        $passwordAccount = $this->createPersistedAccount('Password Mail', 'password@example.com');
        $oauthWithoutTokens = $this->createPersistedOAuthAccount('OAuth Offline', 'offline@gmail.com', null, null);
        $oauthWithTokens = $this->createPersistedOAuthAccount('OAuth Online', 'online@gmail.com', 'encrypted-access', 'encrypted-refresh');
        $dispatched = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::exactly(2))
            ->method('dispatch')
            ->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
                $dispatched[] = $message;

                return new Envelope($message);
            });

        (new RunScheduledSyncMessageHandler($this->accounts, $bus))(new RunScheduledSyncMessage());

        $ids = [];

        foreach ($dispatched as $message) {
            self::assertInstanceOf(SyncAccountMessage::class, $message);
            $ids[] = $message->accountId;
        }

        sort($ids);
        $expected = [$passwordAccount->getId()->toRfc4122(), $oauthWithTokens->getId()->toRfc4122()];
        sort($expected);
        self::assertSame($expected, $ids);
        self::assertNotContains($oauthWithoutTokens->getId()->toRfc4122(), $ids);
    }

    public function testDispatchesNothingWithoutAccounts(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        (new RunScheduledSyncMessageHandler($this->accounts, $bus))(new RunScheduledSyncMessage());
    }

    private function createPersistedOAuthAccount(string $name, string $email, ?string $encryptedAccessToken, ?string $encryptedRefreshToken): Account
    {
        $account = new Account(
            name: $name,
            emailAddress: $email,
            provider: MailProvider::Gmail,
            imapHost: 'imap.gmail.com',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmail.com',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
            authType: AuthType::OAuth2,
        );
        $account->setStatus(AccountStatus::Disconnected);
        $account->setEncryptedAccessToken($encryptedAccessToken);
        $account->setEncryptedRefreshToken($encryptedRefreshToken);
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    private function createPersistedAccount(string $name, string $email): Account
    {
        $account = new Account(
            name: $name,
            emailAddress: $email,
            provider: MailProvider::Gmx,
            imapHost: 'imap.gmx.net',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmx.net',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
        $account->setEncryptedPassword($this->encryption->encrypt('scheduled-password'));
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }
}
