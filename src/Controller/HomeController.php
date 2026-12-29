<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Message;
use App\Enum\SpecialFolderRole;
use App\Repository\AccountRepository;
use App\Repository\FolderRepository;
use App\Repository\MessageListFilter;
use App\Repository\MessageRepository;
use App\Service\Inbox\MailboxNavigationBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class HomeController extends AbstractController
{
    private const int PER_PAGE = 25;

    public function __construct(
        private readonly MessageRepository $messages,
        private readonly AccountRepository $accounts,
        private readonly FolderRepository $folders,
        private readonly MailboxNavigationBuilder $navigation,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $accountId = $request->query->getString('account');
        $selectedAccount = null;

        if ('' !== $accountId) {
            $selectedAccount = $this->accounts->findOneById($accountId) ?? throw $this->createNotFoundException();
        }

        $unreadOnly = $request->query->getBoolean('unread');
        $filter = new MessageListFilter(
            account: $selectedAccount,
            inboxOnly: true,
            unreadOnly: $unreadOnly,
        );
        [$messages, $page, $totalPages, $totalMessages] = $this->loadPage($filter, $request);
        $routeParams = [];

        if (null !== $selectedAccount) {
            $routeParams['account'] = $selectedAccount->getId()->toRfc4122();
        }

        if ($unreadOnly) {
            $routeParams['unread'] = 1;
        }

        $toggleParams = $routeParams;
        unset($toggleParams['unread']);

        if (!$unreadOnly) {
            $toggleParams['unread'] = 1;
        }

        $filterToggleUrl = $this->generateUrl('app_home', $toggleParams);
        $navigation = $this->navigation->build();

        return $this->render('home.html.twig', [
            'messages' => $messages,
            'page' => $page,
            'total_pages' => $totalPages,
            'total_messages' => $totalMessages,
            'unread_only' => $unreadOnly,
            'selected_account' => $selectedAccount,
            'selected_account_id' => $selectedAccount?->getId()->toRfc4122(),
            'current_folder_id' => null,
            'navigation' => $navigation,
            'route_name' => 'app_home',
            'route_params' => $routeParams,
            'filter_toggle_url' => $filterToggleUrl,
            'empty_state' => $this->inboxEmptyState([] !== $navigation['accounts'], $unreadOnly, $filterToggleUrl),
        ]);
    }

    #[Route('/folders/{id}', name: 'app_folder_show', methods: ['GET'])]
    public function folder(string $id, Request $request): Response
    {
        $folder = $this->folders->findOneById($id) ?? throw $this->createNotFoundException();
        $folderId = $folder->getId()->toRfc4122();
        $unreadOnly = $request->query->getBoolean('unread');
        $filter = new MessageListFilter(
            folder: $folder,
            unreadOnly: $unreadOnly,
        );
        [$messages, $page, $totalPages, $totalMessages] = $this->loadPage($filter, $request);
        $routeParams = ['id' => $folderId];

        if ($unreadOnly) {
            $routeParams['unread'] = 1;
        }

        $toggleParams = ['id' => $folderId];

        if (!$unreadOnly) {
            $toggleParams['unread'] = 1;
        }

        $filterToggleUrl = $this->generateUrl('app_folder_show', $toggleParams);
        $navigation = $this->navigation->build();
        $folderLabel = SpecialFolderRole::Other === $folder->getRole()
            ? $folder->getName()
            : $this->translator->trans('account.folder.role.'.$folder->getRole()->value);

        return $this->render('inbox/folder.html.twig', [
            'folder' => $folder,
            'folder_label' => $folderLabel,
            'account' => $folder->getAccount(),
            'messages' => $messages,
            'page' => $page,
            'total_pages' => $totalPages,
            'total_messages' => $totalMessages,
            'unread_only' => $unreadOnly,
            'selected_account' => null,
            'selected_account_id' => null,
            'current_folder_id' => $folderId,
            'navigation' => $navigation,
            'route_name' => 'app_folder_show',
            'route_params' => $routeParams,
            'filter_toggle_url' => $filterToggleUrl,
            'empty_state' => $this->folderEmptyState($unreadOnly, $filterToggleUrl),
        ]);
    }

    /**
     * @return array{0: list<Message>, 1: int, 2: int, 3: int}
     */
    private function loadPage(MessageListFilter $filter, Request $request): array
    {
        $totalMessages = $this->messages->countMatching($filter);
        $totalPages = max(1, (int) ceil($totalMessages / self::PER_PAGE));
        $page = min(max(1, $request->query->getInt('page', 1)), $totalPages);
        $messages = $this->messages->findPage($filter, self::PER_PAGE, ($page - 1) * self::PER_PAGE);

        return [$messages, $page, $totalPages, $totalMessages];
    }

    /**
     * @return array{title: string, description: string, action_label?: string, action_url?: string}
     */
    private function inboxEmptyState(bool $hasAccounts, bool $unreadOnly, string $filterToggleUrl): array
    {
        if (!$hasAccounts) {
            return [
                'title' => $this->translator->trans('inbox.empty.no_accounts.title'),
                'description' => $this->translator->trans('inbox.empty.no_accounts.description'),
                'action_label' => $this->translator->trans('inbox.empty.no_accounts.action'),
                'action_url' => $this->generateUrl('app_account_new'),
            ];
        }

        if ($unreadOnly) {
            return [
                'title' => $this->translator->trans('inbox.empty.unread_inbox.title'),
                'description' => $this->translator->trans('inbox.empty.unread_inbox.description'),
                'action_label' => $this->translator->trans('inbox.show_all'),
                'action_url' => $filterToggleUrl,
            ];
        }

        return [
            'title' => $this->translator->trans('inbox.empty.inbox.title'),
            'description' => $this->translator->trans('inbox.empty.inbox.description'),
            'action_label' => $this->translator->trans('inbox.empty.inbox.action'),
            'action_url' => $this->generateUrl('app_accounts_index'),
        ];
    }

    /**
     * @return array{title: string, description: string, action_label?: string, action_url?: string}
     */
    private function folderEmptyState(bool $unreadOnly, string $filterToggleUrl): array
    {
        if ($unreadOnly) {
            return [
                'title' => $this->translator->trans('inbox.empty.unread_folder.title'),
                'description' => $this->translator->trans('inbox.empty.unread_folder.description'),
                'action_label' => $this->translator->trans('inbox.show_all'),
                'action_url' => $filterToggleUrl,
            ];
        }

        return [
            'title' => $this->translator->trans('inbox.empty.folder.title'),
            'description' => $this->translator->trans('inbox.empty.folder.description'),
        ];
    }
}
