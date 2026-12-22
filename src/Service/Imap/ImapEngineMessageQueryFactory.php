<?php

declare(strict_types=1);

namespace App\Service\Imap;

use DirectoryTree\ImapEngine\Connection\ImapQueryBuilder;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\MessageQuery;
use DirectoryTree\ImapEngine\MessageQueryInterface;

final readonly class ImapEngineMessageQueryFactory implements MessageQueryFactoryInterface
{
    public function create(FolderInterface $folder, array $uids): MessageQueryInterface
    {
        return new MessageQuery($folder, (new ImapQueryBuilder())->uid($uids));
    }
}
