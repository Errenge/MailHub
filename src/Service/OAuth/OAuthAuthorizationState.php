<?php

declare(strict_types=1);

namespace App\Service\OAuth;

final readonly class OAuthAuthorizationState
{
    public function __construct(
        public OAuthProvider $provider,
        public string $state,
        #[\SensitiveParameter]
        public string $codeVerifier,
        public \DateTimeImmutable $createdAt,
        public ?string $accountId = null,
    ) {
    }

    /**
     * @return array<string, string|null>
     */
    public function __debugInfo(): array
    {
        return [
            'provider' => $this->provider->value,
            'createdAt' => $this->createdAt->format(\DATE_ATOM),
            'accountId' => $this->accountId,
        ];
    }
}
