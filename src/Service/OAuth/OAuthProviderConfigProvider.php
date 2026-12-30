<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use App\Service\OAuth\Exception\OAuthConfigurationException;

/**
 * Builds provider-specific endpoints, minimal scopes, and client settings from
 * environment values. Missing or invalid values fail only when OAuth is used,
 * so the application and non-OAuth accounts keep working without OAuth setup.
 */
final readonly class OAuthProviderConfigProvider
{
    private const GOOGLE_AUTHORIZE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const GOOGLE_TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const GOOGLE_RESOURCE_OWNER_URL = 'https://openidconnect.googleapis.com/v1/userinfo';
    private const GOOGLE_SCOPES = ['https://mail.google.com/'];

    private const MICROSOFT_AUTHORIZE_URL_TEMPLATE = 'https://login.microsoftonline.com/%s/oauth2/v2.0/authorize';
    private const MICROSOFT_TOKEN_URL_TEMPLATE = 'https://login.microsoftonline.com/%s/oauth2/v2.0/token';
    private const MICROSOFT_RESOURCE_OWNER_URL = 'https://graph.microsoft.com/oidc/userinfo';
    private const MICROSOFT_SCOPES = [
        'offline_access',
        'https://outlook.office.com/IMAP.AccessAsUser.All',
        'https://outlook.office.com/SMTP.Send',
    ];

    public function __construct(
        private string $googleClientId = '',
        #[\SensitiveParameter]
        private string $googleClientSecret = '',
        private string $googleRedirectUri = '',
        private string $microsoftClientId = '',
        #[\SensitiveParameter]
        private string $microsoftClientSecret = '',
        private string $microsoftRedirectUri = '',
        private string $microsoftTenant = 'common',
    ) {
    }

    public function isConfigured(OAuthProvider $provider): bool
    {
        try {
            $this->get($provider);

            return true;
        } catch (OAuthConfigurationException) {
            return false;
        }
    }

    public function get(OAuthProvider $provider): OAuthProviderConfig
    {
        return match ($provider) {
            OAuthProvider::Google => $this->googleConfig(),
            OAuthProvider::Microsoft => $this->microsoftConfig(),
        };
    }

    /**
     * @return array<string, bool>
     */
    public function __debugInfo(): array
    {
        return [
            'googleConfigured' => $this->isConfigured(OAuthProvider::Google),
            'microsoftConfigured' => $this->isConfigured(OAuthProvider::Microsoft),
        ];
    }

    private function googleConfig(): OAuthProviderConfig
    {
        $clientId = $this->requireValue($this->googleClientId);
        $clientSecret = $this->requireValue($this->googleClientSecret);
        $redirectUri = $this->validateRedirectUri($this->googleRedirectUri);

        return new OAuthProviderConfig(
            provider: OAuthProvider::Google,
            clientId: $clientId,
            clientSecret: $clientSecret,
            redirectUri: $redirectUri,
            authorizeUrl: self::GOOGLE_AUTHORIZE_URL,
            tokenUrl: self::GOOGLE_TOKEN_URL,
            resourceOwnerUrl: self::GOOGLE_RESOURCE_OWNER_URL,
            scopes: self::GOOGLE_SCOPES,
            authorizationParameters: [
                'access_type' => 'offline',
                'prompt' => 'consent',
            ],
        );
    }

    private function microsoftConfig(): OAuthProviderConfig
    {
        $clientId = $this->requireValue($this->microsoftClientId);
        $clientSecret = $this->requireValue($this->microsoftClientSecret);
        $redirectUri = $this->validateRedirectUri($this->microsoftRedirectUri);
        $tenant = $this->validateTenant($this->microsoftTenant);

        return new OAuthProviderConfig(
            provider: OAuthProvider::Microsoft,
            clientId: $clientId,
            clientSecret: $clientSecret,
            redirectUri: $redirectUri,
            authorizeUrl: \sprintf(self::MICROSOFT_AUTHORIZE_URL_TEMPLATE, $tenant),
            tokenUrl: \sprintf(self::MICROSOFT_TOKEN_URL_TEMPLATE, $tenant),
            resourceOwnerUrl: self::MICROSOFT_RESOURCE_OWNER_URL,
            scopes: self::MICROSOFT_SCOPES,
        );
    }

    private function requireValue(string $value): string
    {
        if (1 === preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new OAuthConfigurationException('OAuth client configuration is invalid.', 'OAUTH_CONFIGURATION_INVALID');
        }

        $trimmed = trim($value);

        if ('' === $trimmed) {
            throw new OAuthConfigurationException('OAuth client configuration is incomplete.', 'OAUTH_CONFIGURATION_MISSING');
        }

        return $trimmed;
    }

    private function validateRedirectUri(string $redirectUri): string
    {
        if (1 === preg_match('/[\x00-\x1F\x7F]/', $redirectUri)) {
            throw new OAuthConfigurationException('OAuth redirect URI is invalid.', 'OAUTH_CONFIGURATION_INVALID');
        }

        $trimmed = trim($redirectUri);

        if ('' === $trimmed || 1 === preg_match('/\s/', $trimmed)) {
            throw new OAuthConfigurationException('OAuth redirect URI is invalid.', 'OAUTH_CONFIGURATION_INVALID');
        }

        $parts = parse_url($trimmed);

        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new OAuthConfigurationException('OAuth redirect URI is invalid.', 'OAUTH_CONFIGURATION_INVALID');
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $host = str_starts_with($host, '[') && str_ends_with($host, ']') ? substr($host, 1, -1) : $host;
        $isLocalHttp = 'http' === $scheme && \in_array($host, ['localhost', '127.0.0.1', '::1'], true);

        if ('https' !== $scheme && !$isLocalHttp) {
            throw new OAuthConfigurationException('OAuth redirect URI must use HTTPS (HTTP is only allowed for localhost).', 'OAUTH_CONFIGURATION_INVALID');
        }

        if (isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new OAuthConfigurationException('OAuth redirect URI is invalid.', 'OAUTH_CONFIGURATION_INVALID');
        }

        return $trimmed;
    }

    private function validateTenant(string $tenant): string
    {
        if (1 === preg_match('/[\x00-\x1F\x7F]/', $tenant)) {
            throw new OAuthConfigurationException('OAuth Microsoft tenant is invalid.', 'OAUTH_CONFIGURATION_INVALID');
        }

        $trimmed = trim($tenant);

        if ('' === $trimmed) {
            $trimmed = 'common';
        }

        if (1 !== preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{0,254}$/', $trimmed)) {
            throw new OAuthConfigurationException('OAuth Microsoft tenant is invalid.', 'OAUTH_CONFIGURATION_INVALID');
        }

        return $trimmed;
    }
}
