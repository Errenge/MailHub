<?php

declare(strict_types=1);

namespace App\Tests\Service\Account;

use App\Service\Account\AccountErrorMessageResolver;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class AccountErrorMessageResolverTest extends KernelTestCase
{
    public function testResolvesKnownOAuthAndConnectionErrorsToGermanMessages(): void
    {
        self::bootKernel();
        $resolver = self::getContainer()->get(AccountErrorMessageResolver::class);
        self::assertInstanceOf(AccountErrorMessageResolver::class, $resolver);

        $codes = [
            'OAUTH_CONFIGURATION_MISSING',
            'OAUTH_CONFIGURATION_INVALID',
            'OAUTH_AUTH_TYPE_INVALID',
            'OAUTH_PROVIDER_UNSUPPORTED',
            'OAUTH_RECONNECT_REQUIRED',
            'OAUTH_REFRESH_FAILED',
            'OAUTH_REFRESH_BACKOFF',
            'OAUTH_REFRESH_IN_PROGRESS',
            'OAUTH_INVALID_ACCOUNT',
            'OAUTH_ACCESS_DENIED',
            'OAUTH_AUTHORIZATION_FAILED',
            'OAUTH_STATE_INVALID',
            'OAUTH_STATE_EXPIRED',
            'OAUTH_CODE_INVALID',
            'OAUTH_CODE_EXCHANGE_FAILED',
            'OAUTH_TOKEN_RESPONSE_INVALID',
            'OAUTH_REFRESH_TOKEN_MISSING',
            'OAUTH_SCOPE_MISSING',
            'OAUTH_FLOW_FAILED',
            'OAUTH_TOKEN_FAILED',
            'IMAP_OPERATION_FAILED',
        ];
        $fallback = $resolver->resolve('DOES_NOT_EXIST');

        foreach ($codes as $code) {
            $message = $resolver->resolve($code);
            self::assertNotNull($message, $code);
            self::assertNotSame($fallback, $message, $code);
        }

        self::assertStringContainsString('Berechtigungen', (string) $resolver->resolve('OAUTH_SCOPE_MISSING'));
        self::assertStringContainsString('App-Passwort', (string) $resolver->resolve('IMAP_AUTHENTICATION_FAILED'));
        self::assertNull($resolver->resolve(null));
        self::assertNull($resolver->resolve(''));
    }
}
