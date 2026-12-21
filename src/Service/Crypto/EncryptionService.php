<?php

declare(strict_types=1);

namespace App\Service\Crypto;

use App\Service\Crypto\Exception\DecryptionFailedException;
use App\Service\Crypto\Exception\InvalidEncryptionKeyException;

final readonly class EncryptionService
{
    private \SensitiveParameterValue $key;

    public function __construct(#[\SensitiveParameter] string $encryptionKey)
    {
        if ('' === $encryptionKey) {
            throw new InvalidEncryptionKeyException('APP_ENCRYPTION_KEY is missing.');
        }

        $decodedKey = base64_decode($encryptionKey, true);

        if (false === $decodedKey || \SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== \strlen($decodedKey)) {
            throw new InvalidEncryptionKeyException('APP_ENCRYPTION_KEY must be a base64-encoded 32-byte key.');
        }

        $this->key = new \SensitiveParameterValue($decodedKey);
    }

    public function encrypt(#[\SensitiveParameter] string $plaintext): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, $this->key());

        return base64_encode($nonce.$ciphertext);
    }

    public function decrypt(#[\SensitiveParameter] string $payload): string
    {
        $decoded = base64_decode($payload, true);

        if (false === $decoded || \strlen($decoded) <= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new DecryptionFailedException('Encrypted payload is malformed.');
        }

        $nonce = substr($decoded, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = substr($decoded, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plaintext = sodium_crypto_secretbox_open($ciphertext, $nonce, $this->key());

        if (false === $plaintext) {
            throw new DecryptionFailedException('Encrypted payload could not be decrypted.');
        }

        return $plaintext;
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [];
    }

    private function key(): string
    {
        return $this->key->getValue();
    }
}
