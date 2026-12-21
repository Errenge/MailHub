<?php

declare(strict_types=1);

namespace App\Tests\Service\Crypto;

use App\Service\Crypto\EncryptionService;
use App\Service\Crypto\Exception\DecryptionFailedException;
use App\Service\Crypto\Exception\InvalidEncryptionKeyException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

final class EncryptionServiceTest extends TestCase
{
    private const VALID_KEY = 'dGVzdC1vbmx5LWVuY3J5cHRpb24ta2V5LTMyYnl0ZXM=';

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function providePlaintexts(): iterable
    {
        yield 'empty' => [''];
        yield 'ascii' => ['my-app-password'];
        yield 'unicode' => ['Geheimes Paßwort – 🔐'];
        yield 'multiline' => ["line one\nline two\n"];
        yield 'long' => [str_repeat('secret-', 1000)];
    }

    #[DataProvider('providePlaintexts')]
    public function testEncryptAndDecryptRoundTrip(string $plaintext): void
    {
        $service = $this->createService();

        $encrypted = $service->encrypt($plaintext);

        self::assertNotSame($plaintext, $encrypted);
        self::assertSame($plaintext, $service->decrypt($encrypted));
    }

    public function testEncryptionUsesRandomNonce(): void
    {
        $service = $this->createService();

        $first = $service->encrypt('same plaintext');
        $second = $service->encrypt('same plaintext');

        self::assertNotSame($first, $second);
        self::assertSame('same plaintext', $service->decrypt($first));
        self::assertSame('same plaintext', $service->decrypt($second));
    }

    public function testDecryptFailsWithTamperedCiphertext(): void
    {
        $service = $this->createService();
        $encrypted = $service->encrypt('sensitive');
        $decoded = (string) base64_decode($encrypted, true);
        $decoded[\strlen($decoded) - 1] = \chr(\ord($decoded[\strlen($decoded) - 1]) ^ 0xFF);

        $this->expectException(DecryptionFailedException::class);
        $service->decrypt(base64_encode($decoded));
    }

    public function testDecryptFailsWithTamperedNonce(): void
    {
        $service = $this->createService();
        $encrypted = $service->encrypt('sensitive');
        $decoded = (string) base64_decode($encrypted, true);
        $decoded[0] = \chr(\ord($decoded[0]) ^ 0xFF);

        $this->expectException(DecryptionFailedException::class);
        $service->decrypt(base64_encode($decoded));
    }

    public function testDecryptFailsWithWrongKey(): void
    {
        $first = $this->createService(self::VALID_KEY);
        $second = $this->createService($this->generateKey());
        $encrypted = $first->encrypt('sensitive');

        $this->expectException(DecryptionFailedException::class);
        $second->decrypt($encrypted);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideMalformedPayloads(): iterable
    {
        yield 'invalid base64' => ['not valid base64!!!'];
        yield 'empty' => [''];
        yield 'too short' => [base64_encode('short')];
        yield 'nonce only' => [base64_encode(str_repeat("\0", \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES))];
        yield 'nonce plus one byte' => [base64_encode(str_repeat("\0", \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + 1))];
        yield 'nonce plus short ciphertext' => [base64_encode(str_repeat("\0", \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + 15))];
    }

    #[DataProvider('provideMalformedPayloads')]
    public function testDecryptFailsWithMalformedPayload(string $payload): void
    {
        $service = $this->createService();

        $this->expectException(DecryptionFailedException::class);
        $service->decrypt($payload);
    }

    public function testRejectsMissingKey(): void
    {
        $this->expectException(InvalidEncryptionKeyException::class);
        new EncryptionService('');
    }

    public function testRejectsInvalidBase64Key(): void
    {
        $this->expectException(InvalidEncryptionKeyException::class);
        new EncryptionService('not valid base64!!!');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideInvalidKeyLengths(): iterable
    {
        yield '5 bytes' => [base64_encode('short')];
        yield '31 bytes' => [base64_encode(str_repeat('k', 31))];
        yield '33 bytes' => [base64_encode(str_repeat('k', 33))];
    }

    #[DataProvider('provideInvalidKeyLengths')]
    public function testRejectsKeyWithWrongLength(string $key): void
    {
        $this->expectException(InvalidEncryptionKeyException::class);
        new EncryptionService($key);
    }

    public function testDebugInfoDoesNotExposeKey(): void
    {
        $service = $this->createService();

        self::assertSame([], $service->__debugInfo());
    }

    public function testDumpsAndVarExportDoNotExposeKey(): void
    {
        $service = new EncryptionService(self::VALID_KEY);
        $rawKey = 'test-only-encryption-key-32bytes';

        $cloner = new VarCloner();
        $dump = (new CliDumper())->dump($cloner->cloneVar($service), true);
        self::assertIsString($dump);

        ob_start();
        var_dump($service);
        $varDump = (string) ob_get_clean();

        $printR = print_r($service, true);
        $varExport = var_export($service, true);

        foreach ([$dump, $varDump, $printR, $varExport] as $output) {
            self::assertStringNotContainsString(self::VALID_KEY, $output);
            self::assertStringNotContainsString($rawKey, $output);
        }
    }

    private function createService(?string $key = null): EncryptionService
    {
        return new EncryptionService($key ?? $this->generateKey());
    }

    private function generateKey(): string
    {
        return base64_encode(random_bytes(\SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    }
}
