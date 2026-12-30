<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Account;
use App\Entity\Message;
use App\Form\ComposeFormData;
use App\Form\ComposeFormType;
use App\Repository\AccountRepository;
use App\Repository\MessageRepository;
use App\Service\Account\AccountErrorMessageResolver;
use App\Service\Imap\Exception\ImapException;
use App\Service\Mail\AddressListParser;
use App\Service\Mail\Attachment\MailAttachmentInput;
use App\Service\Mail\Exception\MailSendException;
use App\Service\Mail\MailDraft;
use App\Service\Mail\MailSendService;
use App\Service\Mail\MessageContentLoader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ComposeController extends AbstractController
{
    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly MessageRepository $messages,
        private readonly MessageContentLoader $contentLoader,
        private readonly MailSendService $mailSender,
        private readonly AddressListParser $addressParser,
        private readonly AccountErrorMessageResolver $errorMessages,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/compose', name: 'app_compose', methods: ['GET', 'POST'])]
    public function compose(Request $request): Response
    {
        $accounts = $this->accounts->findAllOrderedByName();
        $selectedAccount = null;
        $accountId = $request->query->getString('account');

        if ('' !== $accountId) {
            $selectedAccount = $this->accounts->findOneById($accountId) ?? throw $this->createNotFoundException();
        }

        if (null === $selectedAccount && [] !== $accounts) {
            $selectedAccount = $accounts[0];
        }

        $data = new ComposeFormData();
        $data->account = $selectedAccount;

        return $this->handleCompose(
            $request,
            $data,
            null,
            'new',
            $this->generateUrl('app_compose'),
            $this->generateUrl('app_home'),
            $accounts,
        );
    }

    #[Route('/messages/{id}/reply', name: 'app_message_reply', methods: ['GET', 'POST'])]
    public function reply(string $id, Request $request): Response
    {
        $message = $this->messages->findOneById($id) ?? throw $this->createNotFoundException();

        if (!$this->ensureBodyLoaded($message) && $request->isMethod('GET')) {
            $this->addFlash('warning', $this->translator->trans('compose.warning.body_not_loaded'));
        }

        $data = ComposeFormData::forReply($message, $this->translator);

        return $this->handleCompose(
            $request,
            $data,
            $message,
            'reply',
            $this->generateUrl('app_message_reply', ['id' => $message->getId()->toRfc4122()]),
            $this->generateUrl('app_message_show', ['id' => $message->getId()->toRfc4122()]),
            $this->accounts->findAllOrderedByName(),
        );
    }

    #[Route('/messages/{id}/forward', name: 'app_message_forward', methods: ['GET', 'POST'])]
    public function forwardMessage(string $id, Request $request): Response
    {
        $message = $this->messages->findOneById($id) ?? throw $this->createNotFoundException();

        if (!$this->ensureBodyLoaded($message) && $request->isMethod('GET')) {
            $this->addFlash('warning', $this->translator->trans('compose.warning.body_not_loaded'));
        }

        $data = ComposeFormData::forForward($message, $this->translator);

        return $this->handleCompose(
            $request,
            $data,
            $message,
            'forward',
            $this->generateUrl('app_message_forward', ['id' => $message->getId()->toRfc4122()]),
            $this->generateUrl('app_message_show', ['id' => $message->getId()->toRfc4122()]),
            $this->accounts->findAllOrderedByName(),
        );
    }

    /**
     * @param list<Account> $accounts
     */
    private function handleCompose(
        Request $request,
        ComposeFormData $data,
        ?Message $source,
        string $mode,
        string $actionUrl,
        string $cancelUrl,
        array $accounts,
    ): Response {
        $heading = $this->translator->trans(match ($mode) {
            'reply' => 'compose.title.reply',
            'forward' => 'compose.title.forward',
            default => 'compose.title.new',
        });
        $introKey = match ($mode) {
            'reply' => 'compose.intro.reply',
            'forward' => 'compose.intro.forward',
            default => 'compose.intro.new',
        };
        $intro = $this->translator->trans($introKey, [
            '%subject%' => null === $source ? '' : ($source->getSubject() ?: $this->translator->trans('inbox.no_subject')),
        ]);
        $submitLabel = $this->translator->trans(match ($mode) {
            'reply' => 'compose.form.reply_submit',
            'forward' => 'compose.form.forward_submit',
            default => 'compose.form.submit',
        });
        $title = $heading.' – '.$this->translator->trans('app.name');

        if ([] === $accounts) {
            return $this->render('compose/form.html.twig', [
                'title' => $title,
                'heading' => $heading,
                'intro' => $intro,
                'form' => null,
                'submit_label' => $submitLabel,
                'cancel_url' => $cancelUrl,
            ]);
        }

        $form = $this->createForm(ComposeFormType::class, $data, [
            'action' => $actionUrl,
            'method' => 'POST',
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $response = $this->sendForm($form, $data, $source, $mode);

            if (null !== $response) {
                return $response;
            }
        }

        return $this->render('compose/form.html.twig', [
            'title' => $title,
            'heading' => $heading,
            'intro' => $intro,
            'form' => $form->createView(),
            'submit_label' => $submitLabel,
            'cancel_url' => $cancelUrl,
        ]);
    }

    /**
     * @param FormInterface<ComposeFormData> $form
     */
    private function sendForm(FormInterface $form, ComposeFormData $data, ?Message $source, string $mode): ?Response
    {
        $account = $data->account;

        if (null === $account) {
            $form->addError(new FormError($this->translator->trans('compose.form.error.account_required', [], 'validators')));

            return null;
        }

        $attachments = $this->collectAttachments($data, $form);

        if (null === $attachments) {
            return null;
        }

        $draft = new MailDraft(
            to: $this->addressParser->parse($data->to),
            cc: $this->addressParser->parse($data->cc),
            bcc: $this->addressParser->parse($data->bcc),
            subject: trim($data->subject),
            text: $data->text,
            inReplyTo: 'reply' === $mode ? $source?->getMessageId() : null,
            references: 'reply' === $mode ? ($source?->getReferences() ?? []) : [],
            attachments: $attachments,
        );

        try {
            $result = $this->mailSender->send($account, $draft);
        } catch (MailSendException $exception) {
            $reason = $this->errorMessages->resolve($exception->getErrorCode())
                ?? $this->translator->trans('compose.form.error.send_failed');
            $form->addError(new FormError($reason));

            return null;
        }

        $this->addFlash('success', $this->translator->trans('compose.flash.sent'));

        if (null !== $result->appendErrorCode) {
            $reason = $this->errorMessages->resolve($result->appendErrorCode)
                ?? $this->translator->trans('account.error_codes.unknown');
            $this->addFlash('warning', $this->translator->trans('compose.flash.sent_append_failed', ['%reason%' => $reason]));
        }

        return $this->redirectToRoute('app_home');
    }

    /**
     * @param FormInterface<ComposeFormData> $form
     *
     * @return list<MailAttachmentInput>|null
     */
    private function collectAttachments(ComposeFormData $data, FormInterface $form): ?array
    {
        $attachments = [];

        foreach ($data->attachments as $file) {
            if (!$file instanceof UploadedFile) {
                continue;
            }

            if (!$file->isValid()) {
                $form->addError(new FormError($this->translator->trans('compose.form.error.upload_failed')));

                return null;
            }

            $attachments[] = new MailAttachmentInput($file->getPathname(), $file->getClientOriginalName());
        }

        return $attachments;
    }

    private function ensureBodyLoaded(Message $message): bool
    {
        if (null !== $message->getBodyFetchedAt()) {
            return true;
        }

        try {
            $this->contentLoader->load($message);

            return true;
        } catch (ImapException) {
            // The reply can still be written without the quoted original body.
            return false;
        }
    }
}
