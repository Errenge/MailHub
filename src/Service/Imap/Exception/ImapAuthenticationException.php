<?php

declare(strict_types=1);

namespace App\Service\Imap\Exception;

final class ImapAuthenticationException extends ImapException
{
    public const DEFAULT_ERROR_CODE = 'IMAP_AUTHENTICATION_FAILED';

    public function __construct(
        string $message,
        string $errorCode = self::DEFAULT_ERROR_CODE,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $errorCode, $previous);
    }
}
