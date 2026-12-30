<?php

declare(strict_types=1);

namespace App\Tests\Service\OAuth;

use App\Service\OAuth\Exception\OAuthConfigurationException;
use App\Service\OAuth\OAuthProvider;
use App\Service\OAuth\OAuthProviderConfigProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OAuthProviderConfigProviderTest extends TestCase
{
    public function testBuildsGoogleConfigWithPkceReadyScopesAndOfflineAccess(): void
    {
        $provider = $this->createProvider();

        self::assertTrue($provider->isConfigured(OAuthProvider::Google));
        $config = $provider->get(OAuthProvider::Google);

        self::assertSame(OAuthProvider::Google, $config->provider);
        self::assertSame('google-client-id', $config->clientId);
        self::assertSame('google-client-secret', $config->clientSecret);
        self::assertSame('https://mailhub.example.com/oauth/callback/google', $config->redirectUri);
        self::assertSame('https://accounts.google.com/o/oauth2/v2/auth', $config->authorizeUrl);
        self::assertSame('https://oauth2.googleapis.com/token', $config->tokenUrl);
        self::assertSame(['https://mail.google.com/'], $config->scopes);
        self::assertSame([
            'access_type' => 'offline',
            'prompt' => 'consent',
        ], $config->authorizationParameters);
    }

    public function testBuildsMicrosoftConfigWithConfigurableTenantAndMailScopes(): void
    {
        $provider = $this->createProvider(microsoftTenant: 'contoso.onmicrosoft.com');

        self::assertTrue($provider->isConfigured(OAuthProvider::Microsoft));
        $config = $provider->get(OAuthProvider::Microsoft);

        self::assertSame(OAuthProvider::Microsoft, $config->provider);
        self::assertSame('https://login.microsoftonline.com/contoso.onmicrosoft.com/oauth2/v2.0/authorize', $config->authorizeUrl);
        self::assertSame('https://login.microsoftonline.com/contoso.onmicrosoft.com/oauth2/v2.0/token', $config->tokenUrl);
        self::assertSame([
            'offline_access',
            'https://outlook.office.com/IMAP.AccessAsUser.All',
            'https://outlook.office.com/SMTP.Send',
        ], $config->scopes);
        self::assertSame([], $config->authorizationParameters);
    }

    public function testUsesCommonTenantWhenTenantIsBlank(): void
    {
        $provider = $this->createProvider(microsoftTenant: '   ');

        $config = $provider->get(OAuthProvider::Microsoft);

        self::assertStringContainsString('/common/oauth2/v2.0/authorize', $config->authorizeUrl);
        self::assertStringContainsString('/common/oauth2/v2.0/token', $config->tokenUrl);
    }

    public function testMissingCredentialsFailWithConfigurationErrorWithoutLeakingSecret(): void
    {
        $provider = $this->createProvider(googleClientSecret: '');

        try {
            $provider->get(OAuthProvider::Google);
            self::fail('Expected configuration exception.');
        } catch (OAuthConfigurationException $exception) {
            self::assertSame('OAUTH_CONFIGURATION_MISSING', $exception->getErrorCode());
            self::assertStringNotContainsString('google-client-secret', $exception->getMessage());
        }

        self::assertFalse($provider->isConfigured(OAuthProvider::Google));
        self::assertTrue($provider->isConfigured(OAuthProvider::Microsoft));
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideInvalidRedirectUris(): iterable
    {
        yield 'empty' => [''];
        yield 'relative' => ['/oauth/callback/google'];
        yield 'insecure remote http' => ['http://mailhub.example.com/oauth/callback/google'];
        yield 'with fragment' => ['https://mailhub.example.com/callback#fragment'];
        yield 'with credentials' => ['https://user:pass@mailhub.example.com/callback'];
        yield 'with whitespace' => ['https://mailhub.example.com/callback path'];
    }

    #[DataProvider('provideInvalidRedirectUris')]
    public function testRejectsInvalidRedirectUri(string $redirectUri): void
    {
        $provider = $this->createProvider(googleRedirectUri: $redirectUri);

        try {
            $provider->get(OAuthProvider::Google);
            self::fail('Expected configuration exception.');
        } catch (OAuthConfigurationException $exception) {
            self::assertSame('OAUTH_CONFIGURATION_INVALID', $exception->getErrorCode());
        }
    }

    public function testAllowsLocalhostHttpAndHttpsRedirectUris(): void
    {
        self::assertSame(
            'http://127.0.0.1:8081/oauth/callback/google',
            $this->createProvider(googleRedirectUri: 'http://127.0.0.1:8081/oauth/callback/google')
                ->get(OAuthProvider::Google)->redirectUri,
        );
        self::assertSame(
            'http://[::1]:8081/oauth/callback/google',
            $this->createProvider(googleRedirectUri: 'http://[::1]:8081/oauth/callback/google')
                ->get(OAuthProvider::Google)->redirectUri,
        );
        self::assertSame(
            'http://localhost:8081/oauth/callback/google',
            $this->createProvider(googleRedirectUri: 'http://localhost:8081/oauth/callback/google')
                ->get(OAuthProvider::Google)->redirectUri,
        );
        self::assertSame(
            'https://mailhub.example.com/oauth/callback/google',
            $this->createProvider(googleRedirectUri: 'https://mailhub.example.com/oauth/callback/google')
                ->get(OAuthProvider::Google)->redirectUri,
        );
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideInvalidTenants(): iterable
    {
        yield 'path traversal' => ['../common'];
        yield 'slash' => ['contoso/common'];
        yield 'space' => ['contoso common'];
        yield 'control character' => ["common\n"];
        yield 'too long' => [str_repeat('a', 260)];
    }

    #[DataProvider('provideInvalidTenants')]
    public function testRejectsInvalidMicrosoftTenant(string $tenant): void
    {
        $provider = $this->createProvider(microsoftTenant: $tenant);

        try {
            $provider->get(OAuthProvider::Microsoft);
            self::fail('Expected configuration exception.');
        } catch (OAuthConfigurationException $exception) {
            self::assertSame('OAUTH_CONFIGURATION_INVALID', $exception->getErrorCode());
        }
    }

    public function testDebugInfoDoesNotExposeClientSecret(): void
    {
        $provider = $this->createProvider();
        $config = $provider->get(OAuthProvider::Google);

        foreach ([$config, $provider] as $value) {
            ob_start();
            var_dump($value);
            $dump = (string) ob_get_clean();

            self::assertStringNotContainsString('google-client-secret', $dump);
            self::assertStringNotContainsString('microsoft-client-secret', $dump);
            self::assertStringNotContainsString('clientSecret', $dump);
        }
    }

    private function createProvider(
        string $googleClientId = 'google-client-id',
        string $googleClientSecret = 'google-client-secret',
        string $googleRedirectUri = 'https://mailhub.example.com/oauth/callback/google',
        string $microsoftClientId = 'microsoft-client-id',
        string $microsoftClientSecret = 'microsoft-client-secret',
        string $microsoftRedirectUri = 'https://mailhub.example.com/oauth/callback/microsoft',
        string $microsoftTenant = 'common',
    ): OAuthProviderConfigProvider {
        return new OAuthProviderConfigProvider(
            googleClientId: $googleClientId,
            googleClientSecret: $googleClientSecret,
            googleRedirectUri: $googleRedirectUri,
            microsoftClientId: $microsoftClientId,
            microsoftClientSecret: $microsoftClientSecret,
            microsoftRedirectUri: $microsoftRedirectUri,
            microsoftTenant: $microsoftTenant,
        );
    }
}
