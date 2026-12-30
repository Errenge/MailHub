<?php

declare(strict_types=1);

namespace App\Service\OAuth\Exception;

final class OAuthConfigurationException extends OAuthException
{
    public function __construct(
        string $message = 'OAuth configuration is incomplete.',
        string $errorCode = 'OAUTH_CONFIGURATION_MISSING',
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $errorCode, $previous);
    }
}
