<?php

declare(strict_types=1);

namespace App\Service\Folder;

use App\Entity\Folder;

final class FolderTreeNode
{
    /**
     * @var list<FolderTreeNode>
     */
    public array $children = [];

    /**
     * @param string|null $roleLabelKey translation key for special roles; null for the folder's own leaf name
     */
    public function __construct(
        public readonly Folder $folder,
        public readonly string $displayName,
        public readonly ?string $roleLabelKey,
        public readonly int $unreadCount,
    ) {
    }
}
