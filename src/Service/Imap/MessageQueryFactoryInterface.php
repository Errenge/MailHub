<?php

declare(strict_types=1);

namespace App\Service\Imap;

use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\MessageQueryInterface;

interface MessageQueryFactoryInterface
{
    /**
     * @param list<int> $uids
     */
    public function create(FolderInterface $folder, array $uids): MessageQueryInterface;
}
