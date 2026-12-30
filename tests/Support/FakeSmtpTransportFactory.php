<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Account;
use App\Service\Mail\SmtpTransportFactoryInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;

final class FakeSmtpTransportFactory implements SmtpTransportFactoryInterface
{
    public int $calls = 0;

    public ?Account $lastAccount = null;

    public ?string $lastPassword = null;

    public function __construct(
        private readonly TransportInterface $transport,
    ) {
    }

    public function create(Account $account, #[\SensitiveParameter] string $credential): TransportInterface
    {
        ++$this->calls;
        $this->lastAccount = $account;
        $this->lastPassword = $credential;

        return $this->transport;
    }
}
