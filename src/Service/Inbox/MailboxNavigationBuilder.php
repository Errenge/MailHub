<?php

declare(strict_types=1);

namespace App\Service\Inbox;

use App\Entity\Account;
use App\Repository\AccountRepository;
use App\Repository\MessageRepository;
use App\Service\Folder\FolderTreeBuilder;
use App\Service\Folder\FolderTreeNode;

final readonly class MailboxNavigationBuilder
{
    public function __construct(
        private AccountRepository $accounts,
        private FolderTreeBuilder $folderTreeBuilder,
        private MessageRepository $messages,
    ) {
    }

    /**
     * @return array{
     *     totalInboxUnread: int,
     *     accounts: list<array{account: Account, inboxUnread: int, folders: list<FolderTreeNode>}>
     * }
     */
    public function build(): array
    {
        $accounts = [];

        foreach ($this->accounts->findAllOrderedByName() as $account) {
            $accounts[] = [
                'account' => $account,
                'inboxUnread' => $this->messages->countUnreadInInbox($account),
                'folders' => $this->folderTreeBuilder->build($account),
            ];
        }

        return [
            'totalInboxUnread' => $this->messages->countUnreadInInbox(),
            'accounts' => $accounts,
        ];
    }
}
