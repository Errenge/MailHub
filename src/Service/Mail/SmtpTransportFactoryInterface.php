<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Account;
use Symfony\Component\Mailer\Transport\TransportInterface;

interface SmtpTransportFactoryInterface
{
    public function create(Account $account, #[\SensitiveParameter] string $password): TransportInterface;
}
