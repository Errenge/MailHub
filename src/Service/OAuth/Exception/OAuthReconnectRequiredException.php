<?php

declare(strict_types=1);

namespace App\Service\OAuth\Exception;

final class OAuthReconnectRequiredException extends OAuthTokenException
{
    public function __construct(
        string $message = 'OAuth reconnect is required.',
        string $errorCode = 'OAUTH_RECONNECT_REQUIRED',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $errorCode, $previous);
    }
}
