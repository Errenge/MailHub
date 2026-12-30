<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Account;
use Symfony\Component\Mailer\Transport\TransportInterface;

interface SmtpTransportFactoryInterface
{
    /**
     * @param string $credential Password or OAuth2 access token, depending on the account auth type
     */
    public function create(Account $account, #[\SensitiveParameter] string $credential): TransportInterface;
}
