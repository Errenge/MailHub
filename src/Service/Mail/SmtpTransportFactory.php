<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Dev\DevAccount;
use App\Entity\Account;
use App\Enum\AuthType;
use App\Enum\TlsMode;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;

final readonly class SmtpTransportFactory implements SmtpTransportFactoryInterface
{
    public function __construct(
        private int $timeoutSeconds = 15,
        private string $environment = 'prod',
    ) {
        if ($timeoutSeconds < 1) {
            throw new \InvalidArgumentException('Timeout must be at least 1 second.');
        }
    }

    public function create(Account $account, #[\SensitiveParameter] string $credential): TransportInterface
    {
        if (
            AuthType::Password === $account->getAuthType()
            && DevAccount::isAllowedEnvironment($this->environment)
            && str_ends_with(strtolower($account->getEmailAddress()), '@mailhub.test')
        ) {
            return new DemoSmtpTransport();
        }

        $implicitTls = TlsMode::Implicit === $account->getSmtpTlsMode();
        $authenticators = AuthType::OAuth2 === $account->getAuthType() ? [new XOAuth2Authenticator()] : null;
        $transport = new EsmtpTransport(
            $account->getSmtpHost(),
            $account->getSmtpPort(),
            $implicitTls,
            null,
            null,
            null,
            $authenticators,
        );
        $transport->setUsername($account->getEmailAddress());
        $transport->setPassword($credential);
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
