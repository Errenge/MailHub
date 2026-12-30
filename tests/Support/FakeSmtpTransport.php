<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

final class FakeSmtpTransport implements TransportInterface
{
    /**
     * @var list<array{raw: string, message: RawMessage, envelope: Envelope}>
     */
    public array $sent = [];

    public int $attempts = 0;

    public ?\Throwable $failure = null;

    public function send(RawMessage $message, ?Envelope $envelope = null): SentMessage
    {
        ++$this->attempts;

        if (null !== $this->failure) {
            if ($this->failure instanceof TransportExceptionInterface) {
                throw $this->failure;
            }

            throw new \RuntimeException($this->failure->getMessage(), 0, $this->failure);
        }

        $resolvedEnvelope = $envelope ?? throw new \LogicException('Fake transport requires an explicit envelope.');
        $this->sent[] = [
            'raw' => $message->toString(),
            'message' => $message,
            'envelope' => $resolvedEnvelope,
        ];

        return new SentMessage($message, $resolvedEnvelope);
    }

    public function __toString(): string
    {
        return 'fake://smtp';
    }
}
