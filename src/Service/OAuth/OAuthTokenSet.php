<?php

declare(strict_types=1);

namespace App\Service\OAuth;

/**
 * Tokens returned by an OAuth2 authorization code exchange. Tokens are never
 * printed by debug output.
 */
final readonly class OAuthTokenSet
{
    public function __construct(
        #[\SensitiveParameter]
        public string $accessToken,
        #[\SensitiveParameter]
        public ?string $refreshToken,
        public \DateTimeImmutable $expiresAt,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'expiresAt' => $this->expiresAt->format(\DATE_ATOM),
        ];
    }
}
