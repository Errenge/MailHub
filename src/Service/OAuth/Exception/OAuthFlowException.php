<?php

declare(strict_types=1);

namespace App\Service\OAuth\Exception;

class OAuthFlowException extends OAuthException
{
    public function __construct(
        string $message,
        string $errorCode = 'OAUTH_FLOW_FAILED',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $errorCode, $previous);
    }
}
