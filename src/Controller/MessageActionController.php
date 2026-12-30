<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Folder;
use App\Entity\Message;
use App\Enum\SpecialFolderRole;
use App\Repository\FolderRepository;
use App\Repository\MessageRepository;
use App\Service\Account\AccountErrorMessageResolver;
use App\Service\Imap\Exception\ImapException;
use App\Service\Mail\MailActionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class MessageActionController extends AbstractController
{
    public function __construct(
        private readonly MessageRepository $messages,
        private readonly FolderRepository $folders,
        private readonly MailActionService $mailActions,
        private readonly AccountErrorMessageResolver $errorMessages,
        private readonly TranslatorInterface $translator,
        #[Autowire(service: 'limiter.mail_actions')]
        private readonly RateLimiterFactory $actionLimiter,
    ) {
    }

    #[Route('/messages/{id}/read', name: 'app_message_mark_read', methods: ['POST'])]
    public function markRead(string $id, Request $request): Response
    {
        $message = $this->findMessage($id);
        $this->assertValidCsrfToken($request, $message, 'read');
        $redirect = $this->resolveRedirect($request, $message);

        if (!$this->consumeRateLimit($request)) {
            return $this->redirect($redirect);
        }

        try {
            $this->mailActions->setRead($message, true);
            $this->addFlash('success', $this->translator->trans('message.actions.flash.marked_read'));
        } catch (ImapException $exception) {
            $this->addActionErrorFlash($exception);
        }

        return $this->redirect($redirect);
    }

    #[Route('/messages/{id}/unread', name: 'app_message_mark_unread', methods: ['POST'])]
    public function markUnread(string $id, Request $request): Response
    {
        $message = $this->findMessage($id);
        $this->assertValidCsrfToken($request, $message, 'unread');
        $redirect = $this->resolveRedirect($request, $message);

        if (!$this->consumeRateLimit($request)) {
            return $this->redirect($redirect);
        }

        try {
            $this->mailActions->setRead($message, false);
            $this->addFlash('success', $this->translator->trans('message.actions.flash.marked_unread'));
        } catch (ImapException $exception) {
            $this->addActionErrorFlash($exception);
        }

        return $this->redirect($redirect);
    }

    #[Route('/messages/{id}/flag', name: 'app_message_flag', methods: ['POST'])]
    public function flag(string $id, Request $request): Response
    {
        $message = $this->findMessage($id);
        $this->assertValidCsrfToken($request, $message, 'flag');
        $redirect = $this->resolveRedirect($request, $message);

        if (!$this->consumeRateLimit($request)) {
            return $this->redirect($redirect);
        }

        try {
            $this->mailActions->setFlagged($message, true);
            $this->addFlash('success', $this->translator->trans('message.actions.flash.flagged'));
        } catch (ImapException $exception) {
            $this->addActionErrorFlash($exception);
        }

        return $this->redirect($redirect);
    }

    #[Route('/messages/{id}/unflag', name: 'app_message_unflag', methods: ['POST'])]
    public function unflag(string $id, Request $request): Response
    {
        $message = $this->findMessage($id);
        $this->assertValidCsrfToken($request, $message, 'unflag');
        $redirect = $this->resolveRedirect($request, $message);

        if (!$this->consumeRateLimit($request)) {
            return $this->redirect($redirect);
        }

        try {
            $this->mailActions->setFlagged($message, false);
            $this->addFlash('success', $this->translator->trans('message.actions.flash.unflagged'));
        } catch (ImapException $exception) {
            $this->addActionErrorFlash($exception);
        }

        return $this->redirect($redirect);
    }

    #[Route('/messages/{id}/move', name: 'app_message_move', methods: ['POST'])]
    public function move(string $id, Request $request): Response
    {
        $message = $this->findMessage($id);
        $this->assertValidCsrfToken($request, $message, 'move');
        $redirect = $this->resolveRedirect($request, $message);

        if (!$this->consumeRateLimit($request)) {
            return $this->redirect($redirect);
        }

        $target = $this->folders->findOneById($request->request->getString('folder_id'));

        if (null === $target) {
            $this->addActionErrorFlashByCode('MAIL_ACTION_INVALID_TARGET');

            return $this->redirect($redirect);
        }

        try {
            $this->mailActions->move($message, $target);
            $this->addFlash('success', $this->translator->trans('message.actions.flash.moved', [
                '%folder%' => $this->folderLabel($target),
            ]));
        } catch (ImapException $exception) {
            $this->addActionErrorFlash($exception);
        }

        return $this->redirect($redirect);
    }

    #[Route('/messages/{id}/delete', name: 'app_message_delete', methods: ['POST'])]
    public function delete(string $id, Request $request): Response
    {
        $message = $this->findMessage($id);
        $permanent = $request->request->getBoolean('permanent');
        $this->assertValidCsrfToken($request, $message, $permanent ? 'delete_permanent' : 'delete');
        $fallbackFolderUrl = $this->generateUrl('app_folder_show', ['id' => $message->getFolder()->getId()->toRfc4122()]);
        $redirect = $this->resolveRedirect($request, $message, $permanent ? $fallbackFolderUrl : null);

        if ($permanent && SpecialFolderRole::Trash !== $message->getFolder()->getRole()) {
            $this->addActionErrorFlashByCode('MAIL_ACTION_PERMANENT_DELETE_NOT_ALLOWED');

            return $this->redirect($redirect);
        }

        if (!$this->consumeRateLimit($request)) {
            return $this->redirect($redirect);
        }

        try {
            $this->mailActions->delete($message, $permanent);
            $this->addFlash('success', $this->translator->trans(
                $permanent ? 'message.actions.flash.deleted_permanently' : 'message.actions.flash.deleted_to_trash',
            ));
        } catch (ImapException $exception) {
            $this->addActionErrorFlash($exception);
        }

        return $this->redirect($redirect);
    }

    private function findMessage(string $id): Message
    {
        return $this->messages->findOneById($id) ?? throw $this->createNotFoundException();
    }

    private function assertValidCsrfToken(Request $request, Message $message, string $action): void
    {
        $tokenId = 'message_'.$action.'_'.$message->getId()->toRfc4122();

        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_csrf_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    private function consumeRateLimit(Request $request): bool
    {
        $userKey = $this->getUser()?->getUserIdentifier() ?? $request->getClientIp() ?? 'anonymous';

        if ($this->actionLimiter->create('mail-actions:'.$userKey)->consume(1)->isAccepted()) {
            return true;
        }

        $this->addFlash('error', $this->translator->trans('message.actions.flash.rate_limited'));

        return false;
    }

    private function resolveRedirect(Request $request, Message $message, ?string $permanentDeleteFallback = null): string
    {
        $candidate = $this->sanitizeInternalPath($request->request->getString('redirect'));

        if (null !== $candidate) {
            if (null !== $permanentDeleteFallback && str_starts_with($candidate, '/messages/')) {
                return $permanentDeleteFallback;
            }

            return $candidate;
        }

        return $this->generateUrl('app_folder_show', ['id' => $message->getFolder()->getId()->toRfc4122()]);
    }

    private function sanitizeInternalPath(string $path): ?string
    {
        if ('' === $path || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        if (1 === preg_match('/[\x00-\x1F\x7F]/', $path)) {
            return null;
        }

        $parts = parse_url($path);

        if (false === $parts || isset($parts['scheme']) || isset($parts['host']) || isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $pathPart = rawurldecode($parts['path'] ?? '');

        if (!str_starts_with($pathPart, '/') || str_starts_with($pathPart, '//') || str_contains($pathPart, '\\') || 1 === preg_match('/[\x00-\x1F\x7F]/', $pathPart)) {
            return null;
        }

        if (isset($parts['query']) && 1 === preg_match('/[\x00-\x1F\x7F]/', rawurldecode($parts['query']))) {
            return null;
        }

        return $path;
    }

    private function addActionErrorFlash(ImapException $exception): void
    {
        $this->addActionErrorFlashByCode($exception->getErrorCode());
    }

    private function addActionErrorFlashByCode(string $errorCode): void
    {
        $reason = $this->errorMessages->resolve($errorCode) ?? $this->translator->trans('account.error_codes.unknown');
        $this->addFlash('error', $this->translator->trans('message.actions.flash.failed', ['%reason%' => $reason]));
    }

    private function folderLabel(Folder $folder): string
    {
        return SpecialFolderRole::Other === $folder->getRole()
            ? $folder->getName()
            : $this->translator->trans('account.folder.role.'.$folder->getRole()->value);
    }
}
