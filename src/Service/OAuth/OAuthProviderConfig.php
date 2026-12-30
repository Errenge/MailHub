<?php

declare(strict_types=1);

namespace App\Service\OAuth;

/**
 * Immutable OAuth2 client configuration for one provider. The client secret is
 * never exposed through debug output, logs, or exception messages.
 */
final readonly class OAuthProviderConfig
{
    /**
     * @param list<string>          $scopes
     * @param array<string, string> $authorizationParameters
     */
    public function __construct(
        public OAuthProvider $provider,
        public string $clientId,
        #[\SensitiveParameter]
        public string $clientSecret,
        public string $redirectUri,
        public string $authorizeUrl,
        public string $tokenUrl,
        public string $resourceOwnerUrl,
        public array $scopes,
        public array $authorizationParameters = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'provider' => $this->provider->value,
            'clientId' => $this->clientId,
            'redirectUri' => $this->redirectUri,
            'authorizeUrl' => $this->authorizeUrl,
            'tokenUrl' => $this->tokenUrl,
            'scopes' => $this->scopes,
        ];
    }
}
