<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Account;
use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use App\Service\Crypto\EncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:account:add',
    description: 'Add a new email account with encrypted credentials',
)]
final class AddAccountCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly EncryptionService $encryption,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $name = $this->askRequired($io, 'Account name');
            $email = $this->askRequired($io, 'Email address');
            $providerValue = $io->choice(
                'Provider',
                array_map(static fn (MailProvider $provider): string => $provider->value, MailProvider::cases()),
                MailProvider::Gmx->value,
            );

            if (!\is_string($providerValue)) {
                throw new \InvalidArgumentException('Unknown provider.');
            }

            $provider = MailProvider::tryFrom($providerValue)
                ?? throw new \InvalidArgumentException('Unknown provider.');

            if (MailProvider::Outlook === $provider) {
                throw new \InvalidArgumentException('Outlook/Microsoft 365 requires OAuth2. Create the account in the web UI and connect it there.');
            }

            $imapHost = $provider->defaultImapHost();
            $imapPort = $provider->defaultImapPort();
            $imapTlsMode = $provider->defaultImapTlsMode();

            if (null === $imapHost) {
                $imapHost = $this->askRequired($io, 'IMAP host');
                $imapPort = $this->askPort($io, 'IMAP port', $imapPort);
                $imapTlsMode = $this->askTlsMode($io, 'IMAP encryption', $imapTlsMode);
            }

            $smtpHost = $provider->defaultSmtpHost($email);
            $smtpPort = $provider->defaultSmtpPort();
            $smtpTlsMode = $provider->defaultSmtpTlsMode();

            if (null === $smtpHost) {
                $smtpHost = $this->askRequired($io, 'SMTP host');
                $smtpPort = $this->askPort($io, 'SMTP port', $smtpPort);
                $smtpTlsMode = $this->askTlsMode($io, 'SMTP encryption', $smtpTlsMode);
            }

            $password = $io->askHidden('Mailbox password');

            if (!\is_string($password) || '' === $password) {
                throw new \InvalidArgumentException('Password must not be empty.');
            }

            $account = new Account(
                name: $name,
                emailAddress: $email,
                provider: $provider,
                imapHost: $imapHost,
                imapPort: $imapPort,
                imapTlsMode: $imapTlsMode,
                smtpHost: $smtpHost,
                smtpPort: $smtpPort,
                smtpTlsMode: $smtpTlsMode,
                authType: AuthType::Password,
            );
            $account->setEncryptedPassword($this->encryption->encrypt($password));

            $this->entityManager->persist($account);
            $this->entityManager->flush();

            $io->success(\sprintf('Account "%s" created (%s).', $account->getName(), $account->getId()->toRfc4122()));

            return Command::SUCCESS;
        } catch (MissingInputException) {
            $io->error('Input aborted.');

            return Command::FAILURE;
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }

    private function askRequired(SymfonyStyle $io, string $question): string
    {
        $answer = $io->ask($question);

        if (!\is_string($answer) || '' === trim($answer)) {
            throw new \InvalidArgumentException(\sprintf('%s must not be empty.', $question));
        }

        return trim($answer);
    }

    private function askPort(SymfonyStyle $io, string $question, int $default): int
    {
        $answer = $io->ask($question, (string) $default);

        if (!\is_string($answer) || 1 !== preg_match('/^\d+$/', trim($answer))) {
            throw new \InvalidArgumentException(\sprintf('%s must be a number.', $question));
        }

        return (int) trim($answer);
    }

    private function askTlsMode(SymfonyStyle $io, string $question, TlsMode $default): TlsMode
    {
        $choices = array_map(static fn (TlsMode $mode): string => $mode->value, TlsMode::cases());
        $answer = $io->choice($question, $choices, $default->value);

        if (!\is_string($answer)) {
            throw new \InvalidArgumentException(\sprintf('%s is invalid.', $question));
        }

        return TlsMode::tryFrom($answer) ?? throw new \InvalidArgumentException(\sprintf('%s is invalid.', $question));
    }
}
