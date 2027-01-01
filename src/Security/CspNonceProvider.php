<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Generates one CSP nonce per request and reuses it for templates and the
 * Content-Security-Policy header.
 */
final readonly class CspNonceProvider
{
    public function __construct(
        private RequestStack $requestStack,
    ) {
    }

    public function getNonce(): string
    {
        $request = $this->requestStack->getCurrentRequest();

        if (null === $request) {
            return '';
        }

        return $this->getNonceForRequest($request);
    }

    public function getNonceForRequest(Request $request): string
    {
        $nonce = $request->attributes->get('csp_nonce');

        if (!\is_string($nonce) || '' === $nonce) {
            $nonce = base64_encode(random_bytes(16));
            $request->attributes->set('csp_nonce', $nonce);
        }

        return $nonce;
    }
}
