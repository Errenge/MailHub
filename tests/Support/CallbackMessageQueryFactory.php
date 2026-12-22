<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Imap\MessageQueryFactoryInterface;
use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\MessageQueryInterface;

final class CallbackMessageQueryFactory implements MessageQueryFactoryInterface
{
    /**
     * @var list<array{path: string, uids: list<int>}>
     */
    public array $calls = [];

    /**
     * @var \Closure(FolderInterface, list<int>): MessageQueryInterface
     */
    private readonly \Closure $factory;

    /**
     * @param callable(FolderInterface, list<int>): MessageQueryInterface $factory
     */
    public function __construct(callable $factory)
    {
        $this->factory = $factory(...);
    }

    public function create(FolderInterface $folder, array $uids): MessageQueryInterface
    {
        $this->calls[] = ['path' => $folder->path(), 'uids' => $uids];

        return ($this->factory)($folder, $uids);
    }
}
