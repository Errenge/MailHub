<?php

declare(strict_types=1);

namespace App\Service\OAuth;

final readonly class OAuthAuthorizationResult
{
    public function __construct(
        public OAuthTokenSet $tokens,
        public ?string $accountId = null,
    ) {
    }

    /**
     * @return array<string, string|null>
     */
    public function __debugInfo(): array
    {
        return ['accountId' => $this->accountId];
    }
}
