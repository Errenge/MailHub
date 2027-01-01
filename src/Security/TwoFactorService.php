<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Service\Crypto\EncryptionService;
use App\Service\Crypto\Exception\DecryptionFailedException;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorCodeEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Handles confirmed TOTP setup and one-time backup code generation.
 * TOTP secrets are stored encrypted; backup codes are stored only as hashes.
 */
final readonly class TwoFactorService
{
    private const BACKUP_CODE_COUNT = 10;
    private const BACKUP_CODE_LENGTH = 10;
    private const BACKUP_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private EncryptionService $encryption,
        private TotpAuthenticatorInterface $totpAuthenticator,
        private TotpQrCodeRenderer $qrCodeRenderer,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    /**
     * @return array{secret: string, qr_data_uri: string}
     */
    public function prepareSetup(User $user): array
    {
        if ($user->isTwoFactorEnabled()) {
            throw new \LogicException('Two-factor authentication is already enabled.');
        }

        $secret = $user->getDecryptedTotpSecret();

        if (null === $secret || '' === $secret) {
            $encrypted = $user->getEncryptedTotpSecret();

            if (null !== $encrypted && '' !== $encrypted) {
                try {
                    $secret = $this->encryption->decrypt($encrypted);
                    $user->setDecryptedTotpSecret($secret);
                } catch (DecryptionFailedException) {
                    $secret = null;
                }
            }
        }

        if (null === $secret || '' === $secret) {
            $secret = $this->totpAuthenticator->generateSecret();
            $user->setEncryptedTotpSecret($this->encryption->encrypt($secret));
            $user->setDecryptedTotpSecret($secret);
            $this->entityManager->flush();
        }

        return [
            'secret' => $secret,
            'qr_data_uri' => $this->qrCodeRenderer->renderDataUri($this->totpAuthenticator->getQRContent($user)),
        ];
    }

    /**
     * Confirms the TOTP code and enables 2FA. Returns the plaintext backup
     * codes once; only hashes are persisted.
     *
     * @return list<string>|null null when the code is invalid
     */
    public function confirmSetup(User $user, #[\SensitiveParameter] string $code): ?array
    {
        if ($user->isTwoFactorEnabled()) {
            throw new \LogicException('Two-factor authentication is already enabled.');
        }

        if (!$this->totpAuthenticator->checkCode($user, $code)) {
            return null;
        }

        // Record the setup confirmation code in the bundle's reuse cache so it
        // cannot be replayed for a regular login within its validity window.
        $this->eventDispatcher->dispatch(
            new TwoFactorCodeEvent($user, $code),
            TwoFactorAuthenticationEvents::CODE_VALID,
        );

        $backupCodes = $this->generateBackupCodes();
        $hashes = [];

        foreach ($backupCodes as $backupCode) {
            $hashes[] = password_hash(User::normalizeBackupCode($backupCode), \PASSWORD_BCRYPT, ['cost' => 10]);
        }

        $user->enableTwoFactor($this->clock->now(), $hashes);
        $this->entityManager->flush();

        return $backupCodes;
    }

    public function reset(User $user): void
    {
        $user->resetTwoFactor();
        $this->entityManager->flush();
    }

    /**
     * @return list<string>
     */
    private function generateBackupCodes(): array
    {
        $alphabetLength = \strlen(self::BACKUP_CODE_ALPHABET);
        $codes = [];

        for ($i = 0; $i < self::BACKUP_CODE_COUNT; ++$i) {
            $raw = '';

            for ($j = 0; $j < self::BACKUP_CODE_LENGTH; ++$j) {
                $raw .= self::BACKUP_CODE_ALPHABET[random_int(0, $alphabetLength - 1)];
            }

            $codes[] = substr($raw, 0, 5).'-'.substr($raw, 5);
        }

        return $codes;
    }
}
