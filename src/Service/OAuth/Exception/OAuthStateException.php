<?php

declare(strict_types=1);

namespace App\Service\OAuth\Exception;

final class OAuthStateException extends OAuthFlowException
{
    public function __construct(
        string $message,
        string $errorCode = 'OAUTH_STATE_INVALID',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $errorCode, $previous);
    }
}
