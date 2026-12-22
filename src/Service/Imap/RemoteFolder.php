<?php

declare(strict_types=1);

namespace App\Service\Imap;

final readonly class RemoteFolder
{
    /**
     * @param list<string> $flags
     */
    public function __construct(
        public string $path,
        public string $name,
        public string $delimiter,
        public array $flags,
    ) {
    }

    public function hasFlag(string $flag): bool
    {
        return \in_array(strtolower($flag), array_map(static fn (string $item): string => strtolower($item), $this->flags), true);
    }
}
