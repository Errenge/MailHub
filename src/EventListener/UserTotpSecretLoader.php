<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use App\Service\Crypto\EncryptionService;
use App\Service\Crypto\Exception\DecryptionFailedException;
use Doctrine\ORM\Event\PostLoadEventArgs;

/**
 * Decrypts the user's TOTP secret into a transient property after loading.
 * The encrypted value remains the only persisted representation.
 */
final readonly class UserTotpSecretLoader
{
    public function __construct(
        private EncryptionService $encryption,
    ) {
    }

    public function postLoad(PostLoadEventArgs $args): void
    {
        $entity = $args->getObject();

        if (!$entity instanceof User) {
            return;
        }

        $encrypted = $entity->getEncryptedTotpSecret();

        if (null === $encrypted || '' === $encrypted) {
            $entity->setDecryptedTotpSecret(null);

            return;
        }

        try {
            $entity->setDecryptedTotpSecret($this->encryption->decrypt($encrypted));
        } catch (DecryptionFailedException) {
            // Fail closed: isTotpAuthenticationEnabled() stays true while the
            // configuration is missing, so verification cannot silently bypass 2FA.
            $entity->setDecryptedTotpSecret(null);
        }
    }
}
