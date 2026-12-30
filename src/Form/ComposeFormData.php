<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Account;
use App\Entity\Message;
use App\Service\Mail\MailHtmlBuilder;
use Symfony\Component\Mime\Address;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ComposeFormData
{
    #[Assert\NotNull(message: 'compose.form.error.account_required')]
    public ?Account $account = null;

    #[Assert\NotBlank(message: 'compose.form.error.to_required')]
    public string $to = '';

    public string $cc = '';

    public string $bcc = '';

    #[Assert\NotBlank(message: 'compose.form.error.subject_required')]
    #[Assert\Length(max: 500, maxMessage: 'compose.form.error.subject_too_long')]
    public string $subject = '';

    #[Assert\NotBlank(message: 'compose.form.error.text_required')]
    #[Assert\Length(max: 500000, maxMessage: 'compose.form.error.text_too_long')]
    public string $text = '';

    /**
     * @var array<array-key, mixed>
     */
    public array $attachments = [];

    public static function forReply(Message $message, TranslatorInterface $translator): self
    {
        $data = new self();
        $data->account = $message->getAccount();
        $recipients = [] !== $message->getReplyToAddresses()
            ? $message->getReplyToAddresses()
            : $message->getFromAddresses();
        $data->to = self::formatAddresses($recipients);
        $data->subject = self::withPrefix(
            $message->getSubject(),
            $translator->trans('compose.subject_prefix.reply'),
            '/^(re|aw):\s*/iu',
        );

        $date = $message->getDate() ?? $message->getCreatedAt();
        $intro = $translator->trans('compose.quote.reply_intro', [
            '%date%' => $date->format('d.m.Y H:i'),
            '%sender%' => self::formatAddresses($message->getFromAddresses()),
        ]);
        $original = self::originalText($message);
        $quoted = '' === $original ? '' : '> '.str_replace("\n", "\n> ", $original);
        $data->text = "\n\n".$intro."\n".$quoted;

        return $data;
    }

    public static function forForward(Message $message, TranslatorInterface $translator): self
    {
        $data = new self();
        $data->account = $message->getAccount();
        $data->subject = self::withPrefix(
            $message->getSubject(),
            $translator->trans('compose.subject_prefix.forward'),
            '/^(fwd?|wg):\s*/iu',
        );

        $date = $message->getDate() ?? $message->getCreatedAt();
        $original = self::originalText($message);
        $lines = [
            $translator->trans('compose.quote.forward_header'),
            $translator->trans('compose.quote.forward_from', ['%value%' => self::formatAddresses($message->getFromAddresses())]),
            $translator->trans('compose.quote.forward_date', ['%value%' => $date->format('d.m.Y H:i')]),
            $translator->trans('compose.quote.forward_subject', ['%value%' => $message->getSubject() ?? '']),
            $translator->trans('compose.quote.forward_to', ['%value%' => self::formatAddresses($message->getToAddresses())]),
            '',
            $original,
        ];
        $data->text = "\n\n".implode("\n", $lines);

        return $data;
    }

    /**
     * @param list<array{name: string, email: string}> $addresses
     */
    private static function formatAddresses(array $addresses): string
    {
        $formatted = [];

        foreach ($addresses as $address) {
            $email = trim($address['email']);
            $name = trim($address['name']);

            if ('' === $email) {
                continue;
            }

            try {
                $formatted[] = (new Address($email, $name))->toString();
            } catch (\Throwable) {
                $formatted[] = $email;
            }
        }

        return implode(', ', $formatted);
    }

    private static function withPrefix(?string $subject, string $prefix, string $existingPrefixPattern): string
    {
        $trimmed = trim($subject ?? '');

        if ('' === $trimmed) {
            return $prefix;
        }

        if (1 === preg_match($existingPrefixPattern, $trimmed)) {
            return $trimmed;
        }

        return $prefix.$trimmed;
    }

    private static function originalText(Message $message): string
    {
        $text = $message->getBodyText();

        if (null !== $text && '' !== trim($text)) {
            return trim($text);
        }

        $html = $message->getBodyHtml();

        if (null === $html || '' === trim($html)) {
            return '';
        }

        return (new MailHtmlBuilder())->plainTextFromHtml($html);
    }
}
