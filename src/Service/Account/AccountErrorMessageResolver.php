<?php

declare(strict_types=1);

namespace App\Service\Account;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Maps technical account error codes to user-facing translation keys without
 * exposing raw server responses or credentials.
 */
final readonly class AccountErrorMessageResolver
{
    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    public function resolve(?string $errorCode): ?string
    {
        if (null === $errorCode || '' === $errorCode) {
            return null;
        }

        $key = 'account.error_codes.'.$errorCode;
        $translated = $this->translator->trans($key);

        if ($translated === $key) {
            return $this->translator->trans('account.error_codes.unknown');
        }

        return $translated;
    }
}
