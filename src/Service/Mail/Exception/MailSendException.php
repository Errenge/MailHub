<?php

declare(strict_types=1);

namespace App\Service\Mail\Exception;

final class MailSendException extends \RuntimeException
{
    public const string DEFAULT_ERROR_CODE = 'MAIL_SEND_FAILED';

    public function __construct(
        string $message,
        private readonly string $errorCode = self::DEFAULT_ERROR_CODE,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}
