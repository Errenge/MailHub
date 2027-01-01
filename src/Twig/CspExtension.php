<?php

declare(strict_types=1);

namespace App\Twig;

use App\Security\CspNonceProvider;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class CspExtension extends AbstractExtension
{
    public function __construct(
        private readonly CspNonceProvider $nonceProvider,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('csp_nonce', $this->nonceProvider->getNonce(...)),
        ];
    }
}
