<?php

declare(strict_types=1);

namespace App\Service\Mail;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;

/**
 * Dev/test only SMTP transport for demo accounts without a real mail server.
 */
final class DemoSmtpTransport implements TransportInterface
{
    public function send(RawMessage $message, ?Envelope $envelope = null): SentMessage
    {
        if (null === $envelope) {
            if ($message instanceof Message) {
                $envelope = Envelope::create($message);
            } else {
                throw new \LogicException('Demo SMTP transport requires an explicit envelope.');
            }
        }

        return new SentMessage($message, $envelope);
    }

    public function __toString(): string
    {
        return 'demo://smtp';
    }
}
