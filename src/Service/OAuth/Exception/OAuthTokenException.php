<?php

declare(strict_types=1);

namespace App\Service\OAuth\Exception;

class OAuthTokenException extends OAuthException
{
    public function __construct(
        string $message,
        string $errorCode = 'OAUTH_TOKEN_FAILED',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $errorCode, $previous);
    }
}
