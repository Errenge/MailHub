<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Account;
use App\Service\OAuth\OAuthAccessTokenProviderInterface;

final class FakeOAuthAccessTokenProvider implements OAuthAccessTokenProviderInterface
{
    public int $calls = 0;

    public ?Account $lastAccount = null;

    public ?string $token = 'oauth-access-token';

    public ?\Throwable $exception = null;

    public function getValidAccessToken(Account $account): string
    {
        ++$this->calls;
        $this->lastAccount = $account;

        if (null !== $this->exception) {
            throw $this->exception;
        }

        return $this->token ?? throw new \LogicException('No fake OAuth token configured.');
    }
}
