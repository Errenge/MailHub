<?php

declare(strict_types=1);

namespace App\Service\OAuth\Exception;

final class OAuthReconnectRequiredException extends OAuthTokenException
{
    public const string ERROR_CODE = 'OAUTH_RECONNECT_REQUIRED';

    public function __construct(
        string $message = 'OAuth reconnect is required.',
        string $errorCode = self::ERROR_CODE,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $errorCode, $previous);
    }
}
