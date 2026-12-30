<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\AccountRepository;
use App\Service\Mail\Attachment\MailAttachmentInput;
use App\Service\Mail\Exception\MailSendException;
use App\Service\Mail\MailDraft;
use App\Service\Mail\MailSendService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:mail:send',
    description: 'Send an email through an account SMTP server',
)]
final class SendMailCommand extends Command
{
    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly MailSendService $mailSender,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('account', InputArgument::REQUIRED, 'Account UUID');
        $this->addOption('to', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Recipient address (repeatable)');
        $this->addOption('cc', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'CC address (repeatable)');
        $this->addOption('bcc', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'BCC address (repeatable)');
        $this->addOption('reply-to', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Reply-To address (repeatable)');
        $this->addOption('subject', null, InputOption::VALUE_REQUIRED, 'Subject');
        $this->addOption('text', null, InputOption::VALUE_REQUIRED, 'Plain text body');
        $this->addOption('text-file', null, InputOption::VALUE_REQUIRED, 'Read plain text body from a file');
        $this->addOption('attach', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Attach a file (repeatable)');
        $this->addOption('in-reply-to', null, InputOption::VALUE_REQUIRED, 'Message-ID to reply to');
        $this->addOption('reference', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Reference Message-ID (repeatable)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $id = $input->getArgument('account');

        if (!\is_string($id) || '' === trim($id)) {
            $io->error('Please provide an account UUID.');

            return Command::FAILURE;
        }

        $account = $this->accounts->findOneById(trim($id));

        if (null === $account) {
            $io->error('Account not found.');

            return Command::FAILURE;
        }

        $subject = $input->getOption('subject');

        if (!\is_string($subject) || '' === trim($subject)) {
            $io->error('Please provide a subject.');

            return Command::FAILURE;
        }

        $textOption = $input->getOption('text');
        $textFileOption = $input->getOption('text-file');

        if (null !== $textOption && null !== $textFileOption) {
            $io->error('Use either --text or --text-file, not both.');

            return Command::FAILURE;
        }

        if (null !== $textFileOption) {
            if (!\is_string($textFileOption) || !is_file($textFileOption) || !is_readable($textFileOption)) {
                $io->error('Text file is not readable.');

                return Command::FAILURE;
            }

            $text = file_get_contents($textFileOption);

            if (false === $text) {
                $io->error('Text file is not readable.');

                return Command::FAILURE;
            }
        } elseif (\is_string($textOption)) {
            $text = $textOption;
        } else {
            $io->error('Please provide --text or --text-file.');

            return Command::FAILURE;
        }

        $attachments = [];

        foreach ((array) $input->getOption('attach') as $path) {
            if (!\is_string($path) || '' === $path) {
                continue;
            }

            $attachments[] = new MailAttachmentInput($path, basename($path));
        }

        $inReplyTo = $input->getOption('in-reply-to');
        $draft = new MailDraft(
            to: $this->parseListOption($input->getOption('to')),
            cc: $this->parseListOption($input->getOption('cc')),
            bcc: $this->parseListOption($input->getOption('bcc')),
            subject: trim($subject),
            text: $text,
            replyTo: $this->parseListOption($input->getOption('reply-to')),
            inReplyTo: \is_string($inReplyTo) && '' !== trim($inReplyTo) ? $inReplyTo : null,
            references: $this->parseListOption($input->getOption('reference')),
            attachments: $attachments,
        );

        try {
            $result = $this->mailSender->send($account, $draft);
        } catch (MailSendException $exception) {
            $io->error(\sprintf('%s [%s]', $exception->getMessage(), $exception->getErrorCode()));

            return Command::FAILURE;
        }

        $io->success(\sprintf('Email sent (Message-ID: <%s>).', $result->messageId));

        if (null !== $result->appendErrorCode) {
            $io->warning(\sprintf('Email was sent, but saving to the Sent folder failed [%s].', $result->appendErrorCode));
        }

        return Command::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function parseListOption(mixed $value): array
    {
        $items = [];

        foreach ((array) $value as $entry) {
            if (!\is_string($entry)) {
                continue;
            }

            $trimmed = trim($entry);

            if ('' !== $trimmed) {
                $items[] = $trimmed;
            }
        }

        return $items;
    }
}
