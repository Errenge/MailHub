<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use App\Entity\Account;

interface OAuthAccessTokenProviderInterface
{
    /**
     * Returns a valid access token, refreshing it when needed.
     */
    public function getValidAccessToken(Account $account): string;
}
