<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Account;
use App\Enum\AuthType;
use App\Enum\SpecialFolderRole;
use App\Repository\FolderRepository;
use App\Service\Crypto\EncryptionService;
use App\Service\Crypto\Exception\DecryptionFailedException;
use App\Service\Imap\Exception\ImapException;
use App\Service\Imap\MailboxClientInterface;
use App\Service\Mail\Attachment\MailAttachmentValidator;
use App\Service\Mail\Attachment\OutgoingAttachmentStorage;
use App\Service\Mail\Attachment\StoredAttachment;
use App\Service\Mail\Exception\MailSendException;
use App\Service\OAuth\Exception\OAuthException;
use App\Service\OAuth\OAuthAccessTokenProviderInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Sends mail via the account SMTP server and appends a copy to the IMAP Sent
 * folder. Credentials and mail content are never logged or exposed in errors.
 */
final readonly class MailSendService
{
    public function __construct(
        private EncryptionService $encryption,
        private SmtpTransportFactoryInterface $transportFactory,
        private MailboxClientInterface $mailboxClient,
        private FolderRepository $folders,
        private MailAttachmentValidator $attachmentValidator,
        private OutgoingAttachmentStorage $attachmentStorage,
        private MailHtmlBuilder $htmlBuilder,
        private MessageHtmlSanitizer $htmlSanitizer,
        private RateLimiterFactory $sendLimiter,
        private int $maxMessageBytes,
        private ?OAuthAccessTokenProviderInterface $oauthTokens = null,
    ) {
        if ($maxMessageBytes < 1) {
            throw new \InvalidArgumentException('Max message size must be positive.');
        }
    }

    /**
     * @throws MailSendException
     */
    public function send(Account $account, MailDraft $draft): MailSendResult
    {
        $storedAttachments = [];

        try {
            $credential = $this->resolveCredential($account);
            [$text, $html] = $this->resolveBodies($draft);
            $subject = trim($draft->subject);

            if (1 === preg_match('/[\x00-\x1F\x7F]/', $subject)) {
                throw new MailSendException('Email subject is invalid.', 'MAIL_SEND_INVALID_SUBJECT');
            }

            $to = $this->parseAddresses($draft->to);
            $cc = $this->parseAddresses($draft->cc);
            $bcc = $this->parseAddresses($draft->bcc);
            $replyTo = $this->parseAddresses($draft->replyTo);

            if ([] === $to && [] === $cc && [] === $bcc) {
                throw new MailSendException('Email must have at least one recipient.', 'MAIL_SEND_NO_RECIPIENTS');
            }

            $totalAttachmentBytes = 0;

            foreach ($draft->attachments as $input) {
                $validated = $this->attachmentValidator->validateFile($input->sourcePath, $input->fileName);
                $totalAttachmentBytes += $validated->size;
                $this->attachmentValidator->assertTotalBytes($totalAttachmentBytes);
                $storagePath = $this->attachmentStorage->storeFile($validated->sourcePath);
                $storedAttachments[] = new StoredAttachment(
                    fileName: $validated->fileName,
                    mimeType: $validated->mimeType,
                    size: $validated->size,
                    storagePath: $storagePath,
                );
            }

            $inReplyTo = $this->normalizeOptionalMessageId($draft->inReplyTo);
            $references = $this->normalizeReferences($draft->references, $inReplyTo);

            [$rawMessage, $messageId] = $this->buildRawMessage(
                $account,
                $subject,
                $text,
                $html,
                $to,
                $cc,
                $bcc,
                $replyTo,
                $inReplyTo,
                $references,
                $storedAttachments,
            );

            if (\strlen($rawMessage) > $this->maxMessageBytes) {
                throw new MailSendException('Email message exceeds the size limit.', 'MAIL_SEND_MESSAGE_TOO_LARGE');
            }

            $limiter = $this->sendLimiter->create('mail-send:'.$account->getId()->toRfc4122());

            if (!$limiter->consume(1)->isAccepted()) {
                throw new MailSendException('Too many emails sent for this account.', 'MAIL_SEND_RATE_LIMITED');
            }

            $transport = $this->transportFactory->create($account, $credential);
            $envelope = new Envelope(new Address($account->getEmailAddress()), array_merge($to, $cc, $bcc));
            $sent = $this->sendViaTransport($transport, $rawMessage, $envelope);

            if (null === $sent) {
                throw new MailSendException('Email transport did not accept the message.', 'MAIL_SEND_SMTP_FAILED');
            }

            [$sentFolderPath, $appendErrorCode] = $this->appendToSent($account, $rawMessage);

            return new MailSendResult($messageId, $sentFolderPath, $appendErrorCode, \strlen($rawMessage));
        } finally {
            foreach ($storedAttachments as $attachment) {
                $this->attachmentStorage->delete($attachment->storagePath);
            }
        }
    }

    private function resolveCredential(Account $account): string
    {
        if (AuthType::OAuth2 === $account->getAuthType()) {
            if (null === $this->oauthTokens) {
                throw new MailSendException('OAuth authentication is not configured.', 'MAIL_SEND_AUTH_TYPE_UNSUPPORTED');
            }

            try {
                return $this->oauthTokens->getValidAccessToken($account);
            } catch (OAuthException $exception) {
                throw new MailSendException('OAuth authentication failed.', $exception->getErrorCode(), $exception);
            }
        }

        $encryptedPassword = $account->getEncryptedPassword();

        if (null === $encryptedPassword || '' === $encryptedPassword) {
            throw new MailSendException('No credentials stored for this account.', 'MAIL_SEND_CREDENTIALS_MISSING');
        }

        try {
            return $this->encryption->decrypt($encryptedPassword);
        } catch (DecryptionFailedException $exception) {
            throw new MailSendException('Stored credentials could not be decrypted.', 'MAIL_SEND_CREDENTIALS_INVALID', $exception);
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveBodies(MailDraft $draft): array
    {
        $text = $draft->text;
        $html = null;

        if (null !== $draft->html && '' !== trim($draft->html)) {
            $html = $this->htmlSanitizer->sanitize($draft->html);
        }

        if ('' === trim($text) && null !== $html) {
            $text = $this->htmlBuilder->plainTextFromHtml($html);
        }

        if (null === $html) {
            if ('' === trim($text)) {
                throw new MailSendException('Email body must not be empty.', 'MAIL_SEND_EMPTY_BODY');
            }

            $html = $this->htmlBuilder->fromPlainText($text);
        }

        if ('' === trim($text)) {
            throw new MailSendException('Email body must not be empty.', 'MAIL_SEND_EMPTY_BODY');
        }

        return [$text, $html];
    }

    /**
     * @param list<string> $values
     *
     * @return list<Address>
     */
    private function parseAddresses(array $values): array
    {
        $addresses = [];
        $seen = [];

        foreach ($values as $value) {
            $trimmed = trim($value);

            if ('' === $trimmed) {
                continue;
            }

            try {
                $address = Address::create($trimmed);
            } catch (\Throwable $exception) {
                throw new MailSendException('Invalid email address.', 'MAIL_SEND_INVALID_ADDRESS', $exception);
            }

            $key = strtolower($address->getAddress());

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $addresses[] = $address;
        }

        return $addresses;
    }

    private function normalizeOptionalMessageId(?string $messageId): ?string
    {
        if (null === $messageId) {
            return null;
        }

        $trimmed = trim($messageId, " \t\n\r\0\x0B<>");

        if ('' === $trimmed) {
            return null;
        }

        if (1 === preg_match('/[\x00-\x1F\x7F]/', $trimmed)) {
            throw new MailSendException('Invalid threading header.', 'MAIL_SEND_INVALID_THREADING_HEADER');
        }

        return $trimmed;
    }

    /**
     * @param list<string> $references
     *
     * @return list<string>
     */
    private function normalizeReferences(array $references, ?string $inReplyTo): array
    {
        $normalized = [];

        foreach ($references as $reference) {
            $id = $this->normalizeOptionalMessageId($reference);

            if (null !== $id && !\in_array($id, $normalized, true)) {
                $normalized[] = $id;
            }
        }

        if (null !== $inReplyTo && !\in_array($inReplyTo, $normalized, true)) {
            $normalized[] = $inReplyTo;
        }

        return $normalized;
    }

    /**
     * @param list<Address>          $to
     * @param list<Address>          $cc
     * @param list<Address>          $bcc
     * @param list<Address>          $replyTo
     * @param list<string>           $references
     * @param list<StoredAttachment> $attachments
     *
     * @return array{0: string, 1: string}
     */
    private function buildRawMessage(
        Account $account,
        string $subject,
        string $text,
        string $html,
        array $to,
        array $cc,
        array $bcc,
        array $replyTo,
        ?string $inReplyTo,
        array $references,
        array $attachments,
    ): array {
        $email = new Email();
        $email->from(new Address($account->getEmailAddress(), $account->getName()));

        if ([] !== $to) {
            $email->to(...$to);
        }

        if ([] !== $cc) {
            $email->cc(...$cc);
        }

        if ([] !== $bcc) {
            $email->bcc(...$bcc);
        }

        if ([] !== $replyTo) {
            $email->replyTo(...$replyTo);
        }

        $email->subject($subject);
        $email->text($text);
        $email->html($html);
        $email->date(new \DateTimeImmutable());

        try {
            $email->ensureValidity();
            $messageId = $email->generateMessageId();
            $email->getHeaders()->addIdHeader('Message-ID', $messageId);
        } catch (\Throwable $exception) {
            throw new MailSendException('Could not build email message.', 'MAIL_SEND_BUILD_FAILED', $exception);
        }

        try {
            if (null !== $inReplyTo) {
                $email->getHeaders()->addIdHeader('In-Reply-To', $inReplyTo);
            }

            if ([] !== $references) {
                $email->getHeaders()->addIdHeader('References', $references);
            }
        } catch (\Throwable $exception) {
            throw new MailSendException('Invalid threading header.', 'MAIL_SEND_INVALID_THREADING_HEADER', $exception);
        }

        foreach ($attachments as $attachment) {
            $fullPath = $this->attachmentStorage->resolveExistingPath($attachment->storagePath);

            if (null === $fullPath) {
                throw new MailSendException('Attachment could not be stored.', 'MAIL_ATTACHMENT_STORE_FAILED');
            }

            $email->attachFromPath($fullPath, $attachment->fileName, $attachment->mimeType);
        }

        try {
            return [$email->toString(), $messageId];
        } catch (\Throwable $exception) {
            throw new MailSendException('Could not build email message.', 'MAIL_SEND_BUILD_FAILED', $exception);
        }
    }

    /**
     * @throws MailSendException
     */
    private function sendViaTransport(TransportInterface $transport, string $rawMessage, Envelope $envelope): ?SentMessage
    {
        try {
            return $transport->send(new RawMessage($rawMessage), $envelope);
        } catch (TransportExceptionInterface $exception) {
            throw new MailSendException('Could not send email via SMTP.', 'MAIL_SEND_SMTP_FAILED', $exception);
        } catch (\Throwable $exception) {
            throw new MailSendException('Could not send email via SMTP.', 'MAIL_SEND_SMTP_FAILED', $exception);
        }
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function appendToSent(Account $account, string $rawMessage): array
    {
        try {
            $sentFolder = $this->folders->findOneByAccountAndRole($account, SpecialFolderRole::Sent);
        } catch (\Throwable) {
            return [null, 'MAIL_SEND_SENT_FOLDER_LOOKUP_FAILED'];
        }

        if (null === $sentFolder) {
            return [null, 'MAIL_SEND_SENT_FOLDER_NOT_FOUND'];
        }

        $sentFolderPath = $sentFolder->getName();

        try {
            $session = $this->mailboxClient->openSession($account);

            try {
                $session->appendMessage($sentFolderPath, $rawMessage, ['\\Seen']);
            } finally {
                $session->close();
            }

            return [$sentFolderPath, null];
        } catch (ImapException $exception) {
            return [$sentFolderPath, $exception->getErrorCode()];
        } catch (\Throwable) {
            return [$sentFolderPath, 'IMAP_APPEND_FAILED'];
        }
    }
}
