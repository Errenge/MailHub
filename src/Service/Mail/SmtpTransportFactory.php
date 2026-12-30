<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Account;
use App\Enum\TlsMode;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;

final readonly class SmtpTransportFactory implements SmtpTransportFactoryInterface
{
    public function __construct(
        private int $timeoutSeconds = 15,
    ) {
        if ($timeoutSeconds < 1) {
            throw new \InvalidArgumentException('Timeout must be at least 1 second.');
        }
    }

    public function create(Account $account, #[\SensitiveParameter] string $password): TransportInterface
    {
        $implicitTls = TlsMode::Implicit === $account->getSmtpTlsMode();
        $transport = new EsmtpTransport(
            $account->getSmtpHost(),
            $account->getSmtpPort(),
            $implicitTls,
        );
        $transport->setUsername($account->getEmailAddress());
        $transport->setPassword($password);
        $transport->setAutoTls(true);
        $transport->setRequireTls(true);

        $stream = $transport->getStream();

        if ($stream instanceof SocketStream) {
            $stream->setTimeout((float) $this->timeoutSeconds);
            $stream->setStreamOptions([
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                    'allow_self_signed' => false,
                ],
            ]);
        }

        return $transport;
    }
}
