<?php

declare(strict_types=1);

namespace App\Service\Folder;

use App\Entity\Account;
use App\Entity\Folder;
use App\Enum\SpecialFolderRole;
use App\Repository\FolderRepository;
use App\Repository\MessageRepository;

final readonly class FolderTreeBuilder
{
    public function __construct(
        private FolderRepository $folders,
        private MessageRepository $messages,
    ) {
    }

    /**
     * Builds a nested tree of active folders with unread counters from the local database.
     *
     * @return list<FolderTreeNode>
     */
    public function build(Account $account): array
    {
        $unreadCounts = $this->messages->countUnreadByFolderForAccount($account);
        /** @var array<string, FolderTreeNode> $nodesByName */
        $nodesByName = [];

        foreach ($this->folders->findByAccount($account) as $folder) {
            if (!$folder->isActive()) {
                continue;
            }

            $nodesByName[$folder->getName()] = new FolderTreeNode(
                folder: $folder,
                displayName: $this->displayName($folder),
                roleLabelKey: SpecialFolderRole::Other === $folder->getRole()
                    ? null
                    : 'account.folder.role.'.$folder->getRole()->value,
                unreadCount: $unreadCounts[$folder->getId()->toRfc4122()] ?? 0,
            );
        }

        $roots = [];

        foreach ($nodesByName as $name => $node) {
            $parentName = $this->parentName($name, $node->folder->getDelimiter());

            if (null !== $parentName && isset($nodesByName[$parentName])) {
                $nodesByName[$parentName]->children[] = $node;
            } else {
                $roots[] = $node;
            }
        }

        return $roots;
    }

    private function displayName(Folder $folder): string
    {
        $name = trim($folder->getName());
        $delimiter = $folder->getDelimiter();

        if ('' === $delimiter) {
            return $name;
        }

        $position = strrpos($name, $delimiter);

        if (false === $position) {
            return $name;
        }

        return substr($name, $position + \strlen($delimiter));
    }

    private function parentName(string $name, string $delimiter): ?string
    {
        if ('' === $delimiter) {
            return null;
        }

        $position = strrpos($name, $delimiter);

        if (false === $position || 0 === $position) {
            return null;
        }

        return substr($name, 0, $position);
    }
}
