<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\OAuth\Exception\OAuthStateException;
use App\Service\OAuth\OAuthAuthorizationState;
use App\Service\OAuth\OAuthProvider;
use App\Service\OAuth\OAuthStateStorageInterface;

final class InMemoryOAuthStateStorage implements OAuthStateStorageInterface
{
    public ?OAuthAuthorizationState $saved = null;

    public function save(OAuthAuthorizationState $state): void
    {
        $this->saved = $state;
    }

    public function consume(OAuthProvider $provider, string $providedState): OAuthAuthorizationState
    {
        $state = $this->saved;
        $this->saved = null;

        if (null === $state || $state->provider !== $provider || !hash_equals($state->state, $providedState)) {
            throw new OAuthStateException('OAuth state is invalid.', 'OAUTH_STATE_INVALID');
        }

        return $state;
    }
}
