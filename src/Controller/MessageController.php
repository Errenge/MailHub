<?php

declare(strict_types=1);

namespace App\Controller;

use App\Enum\SpecialFolderRole;
use App\Repository\AttachmentRepository;
use App\Repository\FolderRepository;
use App\Repository\MessageRepository;
use App\Service\Account\AccountErrorMessageResolver;
use App\Service\Attachment\AttachmentFilenameSanitizer;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Imap\Exception\ImapException;
use App\Service\Inbox\MailboxNavigationBuilder;
use App\Service\Mail\MessageContentLoader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class MessageController extends AbstractController
{
    public function __construct(
        private readonly MessageRepository $messages,
        private readonly FolderRepository $folders,
        private readonly AttachmentRepository $attachments,
        private readonly MessageContentLoader $contentLoader,
        private readonly AttachmentStorage $attachmentStorage,
        private readonly AttachmentFilenameSanitizer $filenameSanitizer,
        private readonly AccountErrorMessageResolver $errorMessages,
        private readonly MailboxNavigationBuilder $navigation,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/messages/{id}', name: 'app_message_show', methods: ['GET'])]
    public function show(string $id): Response
    {
        $message = $this->messages->findOneById($id) ?? throw $this->createNotFoundException();
        $loadError = null;

        if (null === $message->getBodyFetchedAt()) {
            try {
                $this->contentLoader->load($message);
            } catch (ImapException $exception) {
                $loadError = $this->errorMessages->resolve($exception->getErrorCode())
                    ?? $this->translator->trans('message.load_failed');
            }
        }

        $folder = $message->getFolder();
        $account = $message->getAccount();
        $folderLabel = SpecialFolderRole::Other === $folder->getRole()
            ? $folder->getName()
            : $this->translator->trans('account.folder.role.'.$folder->getRole()->value);

        return $this->render('message/show.html.twig', [
            'message' => $message,
            'attachments' => $this->attachments->findByMessage($message),
            'folder' => $folder,
            'folder_label' => $folderLabel,
            'account' => $account,
            'load_error' => $loadError,
            'move_folders' => $this->folders->findActiveGroupedByAccount(),
            'navigation' => $this->navigation->build(),
            'selected_account_id' => null,
            'current_folder_id' => $folder->getId()->toRfc4122(),
        ]);
    }

    #[Route('/attachments/{id}', name: 'app_attachment_download', methods: ['GET'])]
    public function downloadAttachment(string $id): Response
    {
        $attachment = $this->attachments->findOneById($id) ?? throw $this->createNotFoundException();
        $storagePath = $attachment->getStoragePath();

        if (null === $storagePath) {
            throw $this->createNotFoundException();
        }

        $filePath = $this->attachmentStorage->resolveExistingPath($storagePath);

        if (null === $filePath) {
            throw $this->createNotFoundException();
        }

        $filename = $this->filenameSanitizer->sanitize($attachment->getFileName());
        $filenameFallback = $this->filenameSanitizer->asciiFallback($filename);
        $disposition = HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $filename,
            $filenameFallback,
        );
        $size = filesize($filePath);
        $response = new StreamedResponse(static function () use ($filePath): void {
            $handle = fopen($filePath, 'r');

            if (false === $handle) {
                return;
            }

            try {
                fpassthru($handle);
            } finally {
                fclose($handle);
            }
        });
        $response->headers->set('Content-Type', $this->safeContentType($attachment->getMimeType()));
        $response->headers->set('Content-Disposition', $disposition);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, no-store');

        if (false !== $size) {
            $response->headers->set('Content-Length', (string) $size);
        }

        return $response;
    }

    private function safeContentType(string $mimeType): string
    {
        $normalized = strtolower(trim($mimeType));

        if (1 !== preg_match('~^[a-z0-9][a-z0-9!#$&^_.+-]*/[a-z0-9][a-z0-9!#$&^_.+-]*$~', $normalized)) {
            return 'application/octet-stream';
        }

        if (str_contains($normalized, 'html')
            || str_contains($normalized, 'script')
            || str_contains($normalized, 'svg')
            || str_contains($normalized, 'xml')
        ) {
            return 'application/octet-stream';
        }

        return $normalized;
    }
}
