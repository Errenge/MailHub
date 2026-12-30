<?php

declare(strict_types=1);

namespace App\Tests\Service\OAuth;

use App\Service\OAuth\Exception\OAuthConfigurationException;
use App\Service\OAuth\Exception\OAuthFlowException;
use App\Service\OAuth\Exception\OAuthStateException;
use App\Service\OAuth\OAuthClientFactory;
use App\Service\OAuth\OAuthFlowService;
use App\Service\OAuth\OAuthProvider;
use App\Service\OAuth\OAuthProviderConfigProvider;
use App\Tests\Support\InMemoryOAuthStateStorage;
use App\Tests\Support\RecordingHttpClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class OAuthFlowServiceTest extends TestCase
{
    private RecordingHttpClient $http;
    private InMemoryOAuthStateStorage $storage;
    private MockClock $clock;
    private OAuthFlowService $flow;

    protected function setUp(): void
    {
        $this->http = new RecordingHttpClient();
        $this->storage = new InMemoryOAuthStateStorage();
        $this->clock = new MockClock('2026-12-30 12:00:00');
        $this->flow = new OAuthFlowService(
            new OAuthProviderConfigProvider(
                googleClientId: 'google-client-id',
                googleClientSecret: 'google-client-secret',
                googleRedirectUri: 'https://mailhub.example.com/oauth/callback/google',
                microsoftClientId: 'microsoft-client-id',
                microsoftClientSecret: 'microsoft-client-secret',
                microsoftRedirectUri: 'https://mailhub.example.com/oauth/callback/microsoft',
                microsoftTenant: 'contoso.onmicrosoft.com',
            ),
            new OAuthClientFactory($this->http, 15.0),
            $this->storage,
            $this->clock,
        );
    }

    public function testGoogleAuthorizationUrlContainsPkceStateScopesAndOfflineAccess(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Google);
        $query = $this->parseQuery($url);

        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);
        self::assertSame('google-client-id', $query['client_id'] ?? null);
        self::assertSame('code', $query['response_type'] ?? null);
        self::assertSame('https://mailhub.example.com/oauth/callback/google', $query['redirect_uri'] ?? null);
        self::assertSame('https://mail.google.com/', $query['scope'] ?? null);
        self::assertSame('offline', $query['access_type'] ?? null);
        self::assertSame('consent', $query['prompt'] ?? null);
        self::assertSame('S256', $query['code_challenge_method'] ?? null);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $query['state'] ?? '');
        self::assertArrayHasKey('code_challenge', $query);

        $saved = $this->storage->saved;
        self::assertNotNull($saved);
        self::assertSame(OAuthProvider::Google, $saved->provider);
        self::assertSame($query['state'], $saved->state);
        self::assertSame($this->base64UrlEncode(hash('sha256', $saved->codeVerifier, true)), $query['code_challenge']);
        self::assertSame([], $this->http->requests);
    }

    public function testMicrosoftAuthorizationUrlUsesConfiguredTenantAndMailScopes(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Microsoft);
        $query = $this->parseQuery($url);

        self::assertStringStartsWith('https://login.microsoftonline.com/contoso.onmicrosoft.com/oauth2/v2.0/authorize?', $url);
        self::assertSame('microsoft-client-id', $query['client_id'] ?? null);
        self::assertSame(
            'offline_access https://outlook.office.com/IMAP.AccessAsUser.All https://outlook.office.com/SMTP.Send',
            $query['scope'] ?? null,
        );
        self::assertSame('S256', $query['code_challenge_method'] ?? null);
        self::assertSame('https://mailhub.example.com/oauth/callback/microsoft', $query['redirect_uri'] ?? null);
    }

    public function testCompleteAuthorizationExchangesCodeWithPkceAndReturnsTokens(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Google);
        $query = $this->parseQuery($url);
        $verifier = (string) $this->storage->saved?->codeVerifier;
        $this->http->queueJson(200, [
            'access_token' => 'access-token-value',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'refresh_token' => 'refresh-token-value',
            'scope' => 'https://mail.google.com/',
        ]);

        $result = $this->flow->completeAuthorization(OAuthProvider::Google, $query['state'] ?? '', 'auth-code-value');

        self::assertSame('access-token-value', $result->tokens->accessToken);
        self::assertSame('refresh-token-value', $result->tokens->refreshToken);
        self::assertNull($result->accountId);
        self::assertGreaterThan($this->clock->now()->getTimestamp() + 3500, $result->tokens->expiresAt->getTimestamp());
        self::assertLessThanOrEqual($this->clock->now()->getTimestamp() + 3600, $result->tokens->expiresAt->getTimestamp());
        self::assertNull($this->storage->saved);

        self::assertCount(1, $this->http->requests);
        $request = $this->http->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://oauth2.googleapis.com/token', $request['url']);
        $form = $this->http->lastRequestForm();
        self::assertSame('authorization_code', $form['grant_type'] ?? null);
        self::assertSame('auth-code-value', $form['code'] ?? null);
        self::assertSame($verifier, $form['code_verifier'] ?? null);
        self::assertSame('https://mailhub.example.com/oauth/callback/google', $form['redirect_uri'] ?? null);
        self::assertSame('google-client-id', $form['client_id'] ?? null);
        self::assertSame('google-client-secret', $form['client_secret'] ?? null);
    }

    public function testCompleteAuthorizationReturnsAccountIdForReconnect(): void
    {
        $accountId = '01900000-0000-7000-8000-000000000001';
        $url = $this->flow->startAuthorization(OAuthProvider::Google, $accountId);
        $query = $this->parseQuery($url);
        $this->http->queueJson(200, [
            'access_token' => 'access-token-value',
            'expires_in' => 3600,
        ]);

        $result = $this->flow->completeAuthorization(OAuthProvider::Google, $query['state'] ?? '', 'auth-code-value');

        self::assertSame($accountId, $result->accountId);
        self::assertNull($result->tokens->refreshToken);
    }

    public function testStateIsSingleUseAndReplayFails(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Google);
        $query = $this->parseQuery($url);
        $this->http->queueJson(200, [
            'access_token' => 'access-token-value',
            'expires_in' => 3600,
        ]);

        $this->flow->completeAuthorization(OAuthProvider::Google, $query['state'] ?? '', 'auth-code-value');

        try {
            $this->flow->completeAuthorization(OAuthProvider::Google, $query['state'] ?? '', 'auth-code-value');
            self::fail('Expected replay to fail.');
        } catch (OAuthStateException $exception) {
            self::assertSame('OAUTH_STATE_INVALID', $exception->getErrorCode());
        }

        self::assertCount(1, $this->http->requests);
    }

    public function testAuthorizationDeniedConsumesStateAndDoesNotCallTokenEndpoint(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Google);
        $query = $this->parseQuery($url);

        try {
            $this->flow->completeAuthorization(OAuthProvider::Google, $query['state'] ?? '', null, 'access_denied');
            self::fail('Expected access denied exception.');
        } catch (OAuthFlowException $exception) {
            self::assertSame('OAUTH_ACCESS_DENIED', $exception->getErrorCode());
            self::assertStringNotContainsString('access_denied', $exception->getMessage());
        }

        self::assertNull($this->storage->saved);
        self::assertSame([], $this->http->requests);
    }

    public function testUnknownAuthorizationErrorIsMappedGenerically(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Google);
        $query = $this->parseQuery($url);

        try {
            $this->flow->completeAuthorization(OAuthProvider::Google, $query['state'] ?? '', null, 'sensitive-upstream-detail');
            self::fail('Expected authorization error.');
        } catch (OAuthFlowException $exception) {
            self::assertSame('OAUTH_AUTHORIZATION_FAILED', $exception->getErrorCode());
            self::assertStringNotContainsString('sensitive-upstream-detail', $exception->getMessage());
        }
    }

    public function testMissingCodeFailsAfterConsumingState(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Google);
        $query = $this->parseQuery($url);

        try {
            $this->flow->completeAuthorization(OAuthProvider::Google, $query['state'] ?? '', '   ');
            self::fail('Expected code error.');
        } catch (OAuthFlowException $exception) {
            self::assertSame('OAUTH_CODE_INVALID', $exception->getErrorCode());
        }

        self::assertNull($this->storage->saved);
        self::assertSame([], $this->http->requests);
    }

    public function testInvalidGrantFromTokenEndpointMapsToInvalidCodeWithoutLeakingDetails(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Google);
        $query = $this->parseQuery($url);
        $this->http->queueJson(400, [
            'error' => 'invalid_grant',
            'error_description' => 'Malformed auth code sensitive-code-detail',
        ]);

        try {
            $this->flow->completeAuthorization(OAuthProvider::Google, $query['state'] ?? '', 'expired-code-value');
            self::fail('Expected code exchange failure.');
        } catch (OAuthFlowException $exception) {
            self::assertSame('OAUTH_CODE_INVALID', $exception->getErrorCode());
            self::assertStringNotContainsString('expired-code-value', $exception->getMessage());
            self::assertStringNotContainsString('sensitive-code-detail', $exception->getMessage());
            self::assertStringNotContainsString('google-client-secret', $exception->getMessage());
        }
    }

    public function testOtherTokenEndpointErrorsAreMappedToGenericExchangeFailure(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Google);
        $query = $this->parseQuery($url);
        $this->http->queueJson(401, [
            'error' => 'invalid_client',
            'error_description' => 'Bad client secret google-client-secret',
        ]);

        try {
            $this->flow->completeAuthorization(OAuthProvider::Google, $query['state'] ?? '', 'auth-code-value');
            self::fail('Expected code exchange failure.');
        } catch (OAuthFlowException $exception) {
            self::assertSame('OAUTH_CODE_EXCHANGE_FAILED', $exception->getErrorCode());
            self::assertStringNotContainsString('google-client-secret', $exception->getMessage());
            self::assertStringNotContainsString('invalid_client', $exception->getMessage());
        }
    }

    public function testTransportFailureIsMappedToGenericExchangeFailure(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Google);
        $query = $this->parseQuery($url);
        $this->http->queueThrowable(new \RuntimeException('network failure with access-token-detail'));

        try {
            $this->flow->completeAuthorization(OAuthProvider::Google, $query['state'] ?? '', 'auth-code-value');
            self::fail('Expected code exchange failure.');
        } catch (OAuthFlowException $exception) {
            self::assertSame('OAUTH_CODE_EXCHANGE_FAILED', $exception->getErrorCode());
            self::assertStringNotContainsString('access-token-detail', $exception->getMessage());
        }
    }

    public function testMissingRequiredScopeIsRejected(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Google);
        $query = $this->parseQuery($url);
        $this->http->queueJson(200, [
            'access_token' => 'access-token-value',
            'expires_in' => 3600,
            'scope' => 'https://www.googleapis.com/auth/gmail.readonly',
        ]);

        try {
            $this->flow->completeAuthorization(OAuthProvider::Google, $query['state'] ?? '', 'auth-code-value');
            self::fail('Expected missing scope error.');
        } catch (OAuthFlowException $exception) {
            self::assertSame('OAUTH_SCOPE_MISSING', $exception->getErrorCode());
            self::assertStringNotContainsString('access-token-value', $exception->getMessage());
        }
    }

    public function testMicrosoftTokenResponseWithoutOfflineAccessScopeIsAccepted(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Microsoft);
        $query = $this->parseQuery($url);
        $this->http->queueJson(200, [
            'access_token' => 'microsoft-access-token',
            'refresh_token' => 'microsoft-refresh-token',
            'expires_in' => 3600,
            'token_type' => 'Bearer',
            'scope' => 'https://outlook.office.com/IMAP.AccessAsUser.All https://outlook.office.com/SMTP.Send',
        ]);

        $result = $this->flow->completeAuthorization(OAuthProvider::Microsoft, $query['state'] ?? '', 'auth-code-value');

        self::assertSame('microsoft-access-token', $result->tokens->accessToken);
        self::assertSame('microsoft-refresh-token', $result->tokens->refreshToken);
        self::assertSame(
            'https://login.microsoftonline.com/contoso.onmicrosoft.com/oauth2/v2.0/token',
            $this->http->requests[0]['url'] ?? null,
        );
    }

    public function testMicrosoftMissingMailScopeIsRejected(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Microsoft);
        $query = $this->parseQuery($url);
        $this->http->queueJson(200, [
            'access_token' => 'microsoft-access-token',
            'refresh_token' => 'microsoft-refresh-token',
            'expires_in' => 3600,
            'scope' => 'https://outlook.office.com/SMTP.Send',
        ]);

        try {
            $this->flow->completeAuthorization(OAuthProvider::Microsoft, $query['state'] ?? '', 'auth-code-value');
            self::fail('Expected missing scope error.');
        } catch (OAuthFlowException $exception) {
            self::assertSame('OAUTH_SCOPE_MISSING', $exception->getErrorCode());
        }
    }

    public function testScopeCheckAcceptsExtraScopesAndNormalizesCaseAndTrailingSlash(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Google);
        $query = $this->parseQuery($url);
        $this->http->queueJson(200, [
            'access_token' => 'access-token-value',
            'expires_in' => 3600,
            'refresh_token' => 'refresh-token-value',
            'scope' => 'HTTPS://MAIL.GOOGLE.COM https://www.googleapis.com/auth/userinfo.email',
        ]);

        $result = $this->flow->completeAuthorization(OAuthProvider::Google, $query['state'] ?? '', 'auth-code-value');

        self::assertSame('access-token-value', $result->tokens->accessToken);
    }

    public function testMissingTokenExpiryIsRejected(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Google);
        $query = $this->parseQuery($url);
        $this->http->queueJson(200, [
            'access_token' => 'access-token-value',
            'token_type' => 'Bearer',
        ]);

        try {
            $this->flow->completeAuthorization(OAuthProvider::Google, $query['state'] ?? '', 'auth-code-value');
            self::fail('Expected invalid token response.');
        } catch (OAuthFlowException $exception) {
            self::assertSame('OAUTH_TOKEN_RESPONSE_INVALID', $exception->getErrorCode());
        }
    }

    public function testInvalidAccountReferenceIsRejected(): void
    {
        try {
            $this->flow->startAuthorization(OAuthProvider::Google, 'not-a-uuid');
            self::fail('Expected invalid account reference.');
        } catch (OAuthFlowException $exception) {
            self::assertSame('OAUTH_INVALID_ACCOUNT', $exception->getErrorCode());
        }

        self::assertNull($this->storage->saved);
    }

    public function testMissingProviderConfigurationPreventsAuthorization(): void
    {
        $flow = new OAuthFlowService(
            new OAuthProviderConfigProvider(),
            new OAuthClientFactory($this->http),
            $this->storage,
            $this->clock,
        );

        $this->expectException(OAuthConfigurationException::class);
        $flow->startAuthorization(OAuthProvider::Google);
    }

    public function testTokenSetDebugInfoDoesNotExposeTokens(): void
    {
        $url = $this->flow->startAuthorization(OAuthProvider::Google);
        $query = $this->parseQuery($url);
        $this->http->queueJson(200, [
            'access_token' => 'secret-access-token',
            'expires_in' => 3600,
            'refresh_token' => 'secret-refresh-token',
        ]);

        $result = $this->flow->completeAuthorization(OAuthProvider::Google, $query['state'] ?? '', 'auth-code-value');

        ob_start();
        var_dump($result, $result->tokens);
        $dump = (string) ob_get_clean();

        self::assertStringNotContainsString('secret-access-token', $dump);
        self::assertStringNotContainsString('secret-refresh-token', $dump);
    }

    /**
     * @return array<string, string>
     */
    private function parseQuery(string $url): array
    {
        $queryString = parse_url($url, \PHP_URL_QUERY);

        if (!\is_string($queryString)) {
            self::fail('Authorization URL has no query string.');
        }

        $parsed = [];
        parse_str($queryString, $parsed);
        $result = [];

        foreach ($parsed as $key => $value) {
            if (\is_string($key) && \is_string($value)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
