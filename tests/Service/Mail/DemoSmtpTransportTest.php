<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Service\Mail\DemoSmtpTransport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

final class DemoSmtpTransportTest extends TestCase
{
    public function testSendReturnsSentMessageWithoutNetwork(): void
    {
        $transport = new DemoSmtpTransport();
        $email = new Email();
        $email->from('work@example.com');
        $email->to('recipient@example.com');
        $email->subject('Demo');
        $email->text('Text');

        $sent = $transport->send($email);

        self::assertStringContainsString('Subject: Demo', $sent->toString());
        self::assertSame('demo://smtp', (string) $transport);

        $envelope = new Envelope(new Address('work@example.com'), [new Address('recipient@example.com')]);
        $rawSent = $transport->send(new RawMessage("Subject: Raw\r\n\r\nBody"), $envelope);
        self::assertSame("Subject: Raw\r\n\r\nBody", $rawSent->toString());
    }

    public function testRawMessageWithoutEnvelopeIsRejected(): void
    {
        $this->expectException(\LogicException::class);
        (new DemoSmtpTransport())->send(new RawMessage('raw'));
    }
}
