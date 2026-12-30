<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Account;
use App\Entity\Folder;

final readonly class MessageListFilter
{
    public function __construct(
        public ?Account $account = null,
        public ?Folder $folder = null,
        public bool $inboxOnly = false,
        public bool $unreadOnly = false,
        public bool $flaggedOnly = false,
    ) {
    }
}
