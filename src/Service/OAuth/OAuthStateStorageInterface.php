<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use App\Service\OAuth\Exception\OAuthStateException;

interface OAuthStateStorageInterface
{
    public function save(OAuthAuthorizationState $state): void;

    /**
     * @throws OAuthStateException
     */
    public function consume(OAuthProvider $provider, string $providedState): OAuthAuthorizationState;
}
