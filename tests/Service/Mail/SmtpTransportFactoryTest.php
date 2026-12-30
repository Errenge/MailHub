<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Entity\Account;
use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use App\Service\Mail\DemoSmtpTransport;
use App\Service\Mail\SmtpTransportFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

final class SmtpTransportFactoryTest extends TestCase
{
    public function testCreatesImplicitTlsTransportWithCertificateValidation(): void
    {
        $factory = new SmtpTransportFactory();
        $transport = $factory->create($this->createAccount(TlsMode::Implicit, 465), 'smtp-secret');

        self::assertInstanceOf(EsmtpTransport::class, $transport);
        self::assertSame('user@example.com', $transport->getUsername());
        self::assertSame('smtp-secret', $transport->getPassword());
        self::assertTrue($transport->isAutoTls());
        self::assertTrue($transport->isTlsRequired());
        $stream = $transport->getStream();
        self::assertInstanceOf(SocketStream::class, $stream);
        self::assertSame('smtp.example.com', $stream->getHost());
        self::assertSame(465, $stream->getPort());
        self::assertTrue($stream->isTLS());
        self::assertSame(15.0, $stream->getTimeout());
        self::assertSame([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ],
        ], $stream->getStreamOptions());
    }

    public function testCreatesStartTlsTransportWithConfiguredTimeout(): void
    {
        $factory = new SmtpTransportFactory(5);
        $transport = $factory->create($this->createAccount(TlsMode::Starttls, 587), 'smtp-secret');

        self::assertInstanceOf(EsmtpTransport::class, $transport);
        self::assertTrue($transport->isAutoTls());
        self::assertTrue($transport->isTlsRequired());
        $stream = $transport->getStream();
        self::assertInstanceOf(SocketStream::class, $stream);
        self::assertSame('smtp.example.com', $stream->getHost());
        self::assertSame(587, $stream->getPort());
        self::assertFalse($stream->isTLS());
        self::assertSame(5.0, $stream->getTimeout());
    }

    public function testCreatesOAuthTransportWithXoauth2Only(): void
    {
        $account = new Account(
            name: 'OAuth Mail',
            emailAddress: 'oauth@mailhub.test',
            provider: MailProvider::Gmail,
            imapHost: 'imap.gmail.com',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmail.com',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
            authType: AuthType::OAuth2,
        );
        $factory = new SmtpTransportFactory(15, 'dev');

        $transport = $factory->create($account, 'oauth-access-token');

        self::assertInstanceOf(EsmtpTransport::class, $transport);
        self::assertSame('oauth@mailhub.test', $transport->getUsername());
        self::assertSame('oauth-access-token', $transport->getPassword());
        self::assertTrue($transport->isAutoTls());
        self::assertTrue($transport->isTlsRequired());

        $property = new \ReflectionProperty(EsmtpTransport::class, 'authenticators');
        $authenticators = $property->getValue($transport);
        self::assertIsArray($authenticators);
        self::assertCount(1, $authenticators);
        $authenticator = $authenticators[0] ?? null;
        self::assertInstanceOf(XOAuth2Authenticator::class, $authenticator);

        $spy = new class extends EsmtpTransport {
            /** @var list<string> */
            public array $commands = [];

            public function __construct()
            {
                parent::__construct('smtp.gmail.com', 587, false);
            }

            /**
             * @param list<int> $codes
             */
            public function executeCommand(string $command, array $codes): string
            {
                $this->commands[] = $command;

                return "235 2.7.0 Accepted\r\n";
            }
        };
        $spy->setUsername('oauth@mailhub.test');
        $spy->setPassword('oauth-access-token');
        $authenticator->authenticate($spy);

        $expected = 'AUTH XOAUTH2 '.base64_encode("user=oauth@mailhub.test\1auth=Bearer oauth-access-token\1\1")."\r\n";
        self::assertSame([$expected], $spy->commands);
    }

    public function testUsesDemoTransportOnlyForDemoAccountsInDevAndTest(): void
    {
        $demoAccount = $this->createAccount(TlsMode::Starttls, 587, 'demo.gmx@mailhub.test');
        $regularAccount = $this->createAccount(TlsMode::Starttls, 587, 'user@example.com');

        $devFactory = new SmtpTransportFactory(15, 'dev');
        self::assertInstanceOf(DemoSmtpTransport::class, $devFactory->create($demoAccount, 'secret'));
        self::assertInstanceOf(EsmtpTransport::class, $devFactory->create($regularAccount, 'secret'));

        $testFactory = new SmtpTransportFactory(15, 'test');
        self::assertInstanceOf(DemoSmtpTransport::class, $testFactory->create($demoAccount, 'secret'));

        $prodFactory = new SmtpTransportFactory(15, 'prod');
        self::assertInstanceOf(EsmtpTransport::class, $prodFactory->create($demoAccount, 'secret'));
    }

    /**
     * @return iterable<string, array{0: int}>
     */
    public static function provideInvalidTimeouts(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-5];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provideInvalidTimeouts')]
    public function testRejectsNonPositiveTimeout(int $timeout): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SmtpTransportFactory($timeout);
    }

    private function createAccount(TlsMode $tlsMode, int $port, string $emailAddress = 'user@example.com'): Account
    {
        return new Account(
            name: 'Work Mail',
            emailAddress: $emailAddress,
            provider: MailProvider::Custom,
            imapHost: 'imap.example.com',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.example.com',
            smtpPort: $port,
            smtpTlsMode: $tlsMode,
        );
    }
}
