<?php

declare(strict_types=1);

namespace App\Service\OAuth\Exception;

final class OAuthTransientException extends OAuthTokenException
{
    public function __construct(
        string $message,
        string $errorCode = 'OAUTH_REFRESH_FAILED',
        private readonly ?\DateTimeImmutable $retryAt = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $errorCode, $previous);
    }

    public function getRetryAt(): ?\DateTimeImmutable
    {
        return $this->retryAt;
    }
}
