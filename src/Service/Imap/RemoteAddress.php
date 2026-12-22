<?php

declare(strict_types=1);

namespace App\Service\Imap;

final readonly class RemoteAddress
{
    public function __construct(
        public string $email,
        public string $name,
    ) {
    }

    /**
     * @return array{name: string, email: string}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'email' => $this->email];
    }
}
