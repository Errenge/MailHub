<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\AccountRepository;
use App\Repository\FolderRepository;
use App\Service\Inbox\MailboxNavigationBuilder;
use App\Service\Search\MessageSearchService;
use App\Service\Search\SearchPageResult;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class SearchController extends AbstractController
{
    private const int PER_PAGE = 25;
    private const int MAX_QUERY_LENGTH = 200;

    public function __construct(
        private readonly MessageSearchService $search,
        private readonly AccountRepository $accounts,
        private readonly FolderRepository $folders,
        private readonly MailboxNavigationBuilder $navigation,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/search', name: 'app_search', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $query = trim($request->query->getString('q'));
        $accountId = $request->query->getString('account');
        $folderId = $request->query->getString('folder');
        $selectedAccount = '' !== $accountId
            ? ($this->accounts->findOneById($accountId) ?? throw $this->createNotFoundException())
            : null;
        $selectedFolder = '' !== $folderId
            ? ($this->folders->findOneById($folderId) ?? throw $this->createNotFoundException())
            : null;
        $error = null;
        $result = new SearchPageResult([], 0, 1, 1);
        $searched = false;

        if ('' !== $query) {
            if (mb_strlen($query) > self::MAX_QUERY_LENGTH) {
                $error = $this->translator->trans('search.error.too_long');
            } else {
                $result = $this->search->search(
                    $query,
                    $selectedAccount,
                    $selectedFolder,
                    $request->query->getInt('page', 1),
                    self::PER_PAGE,
                );
                $searched = true;
            }
        }

        $routeParams = [];

        if ('' !== $query) {
            $routeParams['q'] = $query;
        }

        if (null !== $selectedAccount) {
            $routeParams['account'] = $selectedAccount->getId()->toRfc4122();
        }

        if (null !== $selectedFolder) {
            $routeParams['folder'] = $selectedFolder->getId()->toRfc4122();
        }

        $moveFolders = $this->folders->findActiveGroupedByAccount();
        $folders = [];

        foreach ($moveFolders as $accountFolders) {
            foreach ($accountFolders as $folder) {
                $folders[] = $folder;
            }
        }

        return $this->render('search/index.html.twig', [
            'query' => $query,
            'error' => $error,
            'searched' => $searched,
            'results' => $result->items,
            'total_messages' => $result->total,
            'page' => $result->page,
            'total_pages' => $result->totalPages,
            'selected_account_id' => $selectedAccount?->getId()->toRfc4122(),
            'selected_folder_id' => $selectedFolder?->getId()->toRfc4122(),
            'accounts' => $this->accounts->findAllOrderedByName(),
            'folders' => $folders,
            'move_folders' => $moveFolders,
            'navigation' => $this->navigation->build(),
            'current_folder_id' => null,
            'route_name' => 'app_search',
            'route_params' => $routeParams,
            'empty_state' => $this->emptyState($searched),
        ]);
    }

    /**
     * @return array{title: string, description: string}
     */
    private function emptyState(bool $searched): array
    {
        if (!$searched) {
            return [
                'title' => $this->translator->trans('search.empty.start.title'),
                'description' => $this->translator->trans('search.empty.start.description'),
            ];
        }

        return [
            'title' => $this->translator->trans('search.empty.no_results.title'),
            'description' => $this->translator->trans('search.empty.no_results.description'),
        ];
    }
}
