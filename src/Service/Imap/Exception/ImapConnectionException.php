<?php

declare(strict_types=1);

namespace App\Service\Imap\Exception;

final class ImapConnectionException extends ImapException
{
    public const DEFAULT_ERROR_CODE = 'IMAP_CONNECTION_FAILED';

    public function __construct(
        string $message,
        string $errorCode = self::DEFAULT_ERROR_CODE,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $errorCode, $previous);
    }
}
