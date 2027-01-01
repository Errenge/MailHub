<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Security\TotpQrCodeRenderer;
use App\Security\TwoFactorService;
use App\Service\Crypto\EncryptionService;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;

final class TwoFactorServiceTest extends KernelTestCase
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

    public function testPrepareSetupStoresEncryptedSecretAndLocalQrCode(): void
    {
        $user = $this->createUser();
        $setup = $this->twoFactor->prepareSetup($user);

        self::assertNotSame('', $setup['secret']);
        self::assertStringStartsWith('data:image/svg+xml;base64,', $setup['qr_data_uri']);
        $svg = base64_decode(substr($setup['qr_data_uri'], \strlen('data:image/svg+xml;base64,')), true);
        self::assertIsString($svg);
        self::assertStringContainsString('<svg', $svg);

        $rawEncrypted = $this->connection->fetchOne(
            'SELECT encrypted_totp_secret FROM app_user WHERE id = :id',
            ['id' => $user->getId()->toRfc4122()],
        );
        self::assertIsString($rawEncrypted);
        self::assertNotSame($setup['secret'], $rawEncrypted);
        self::assertStringNotContainsString($setup['secret'], $rawEncrypted);
        self::assertSame($setup['secret'], $this->encryption->decrypt($rawEncrypted));

        // The transient plaintext secret is not persisted and is restored by the postLoad listener.
        $this->entityManager->clear();
        $reloaded = $this->users->findOneByEmail('admin@example.com');
        self::assertNotNull($reloaded);
        self::assertFalse($reloaded->isTwoFactorEnabled());
        self::assertSame($setup['secret'], $reloaded->getDecryptedTotpSecret());

        // Calling prepare again reuses the existing secret until setup is confirmed.
        $secondSetup = $this->twoFactor->prepareSetup($reloaded);
        self::assertSame($setup['secret'], $secondSetup['secret']);
    }

    public function testConfirmSetupRejectsWrongCodeAndEnablesWithBackupCodes(): void
    {
        $user = $this->createUser();
        $setup = $this->twoFactor->prepareSetup($user);

        self::assertNull($this->twoFactor->confirmSetup($user, '000000'));
        self::assertFalse($user->isTwoFactorEnabled());

        $backupCodes = $this->twoFactor->confirmSetup($user, $this->totpCode($setup['secret']));
        self::assertIsArray($backupCodes);
        self::assertCount(10, $backupCodes);
        self::assertCount(10, array_unique($backupCodes));

        foreach ($backupCodes as $backupCode) {
            self::assertMatchesRegularExpression('/^[A-Z2-9]{5}-[A-Z2-9]{5}$/', $backupCode);
            self::assertTrue($user->isBackupCode($backupCode));
            self::assertTrue($user->isBackupCode(strtolower(str_replace('-', ' ', $backupCode))));
        }

        self::assertTrue($user->isTwoFactorEnabled());
        self::assertNotNull($user->getTwoFactorEnabledAt());
        self::assertCount(10, $user->getBackupCodeHashes());

        $rawUser = $this->connection->fetchAssociative(
            'SELECT encrypted_totp_secret, backup_codes FROM app_user WHERE id = :id',
            ['id' => $user->getId()->toRfc4122()],
        );
        self::assertIsArray($rawUser);
        self::assertIsString($rawUser['encrypted_totp_secret']);
        self::assertNotSame($setup['secret'], $rawUser['encrypted_totp_secret']);
        self::assertSame($setup['secret'], $this->encryption->decrypt($rawUser['encrypted_totp_secret']));
        self::assertIsString($rawUser['backup_codes']);
        foreach ($backupCodes as $backupCode) {
            self::assertStringNotContainsString($backupCode, $rawUser['backup_codes']);
        }

        $this->entityManager->clear();
        $reloaded = $this->users->findOneByEmail('admin@example.com');
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->isTwoFactorEnabled());
        self::assertSame($setup['secret'], $reloaded->getDecryptedTotpSecret());
        self::assertCount(10, $reloaded->getBackupCodeHashes());
    }

    public function testConfirmSetupIsRejectedWhenAlreadyEnabled(): void
    {
        $user = $this->createUser();
        $setup = $this->twoFactor->prepareSetup($user);
        self::assertNotNull($this->twoFactor->confirmSetup($user, $this->totpCode($setup['secret'])));

        $this->expectException(\LogicException::class);
        $this->twoFactor->confirmSetup($user, $this->totpCode($setup['secret']));
    }

    public function testResetClearsSecretAndBackupCodes(): void
    {
        $user = $this->createUser();
        $setup = $this->twoFactor->prepareSetup($user);
        self::assertNotNull($this->twoFactor->confirmSetup($user, $this->totpCode($setup['secret'])));

        $this->twoFactor->reset($user);

        self::assertFalse($user->isTwoFactorEnabled());
        self::assertNull($user->getEncryptedTotpSecret());
        self::assertNull($user->getDecryptedTotpSecret());
        self::assertNull($user->getTwoFactorEnabledAt());
        self::assertFalse($user->hasBackupCodes());

        $this->entityManager->clear();
        $reloaded = $this->users->findOneByEmail('admin@example.com');
        self::assertNotNull($reloaded);
        self::assertFalse($reloaded->isTwoFactorEnabled());
        self::assertNull($reloaded->getEncryptedTotpSecret());
    }

    public function testQrCodeRendererReturnsInlineSvgDataUri(): void
    {
        $renderer = new TotpQrCodeRenderer();
        $uri = $renderer->renderDataUri('otpauth://totp/MailHub:admin@example.com?secret=JBSWY3DPEHPK3PXP&issuer=MailHub');

        self::assertStringStartsWith('data:image/svg+xml;base64,', $uri);
        $decoded = base64_decode(substr($uri, \strlen('data:image/svg+xml;base64,')), true);
        self::assertIsString($decoded);
        self::assertStringContainsString('<svg', $decoded);
        self::assertStringNotContainsString('https://api', $decoded);
    }

    private function createUser(): User
    {
        $user = new User('admin@example.com', 'hash');
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    private function totpCode(string $secret): string
    {
        if ('' === $secret) {
            throw new \InvalidArgumentException('TOTP secret must not be empty.');
        }

        return TOTP::create($secret, 30, 'sha1', 6, clock: new NativeClock())->now();
    }
}
