<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Security\CspNonceProvider;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sets security headers, a nonce-based Content-Security-Policy, and in prod
 * redirects insecure HTTP requests to HTTPS and emits HSTS.
 */
final readonly class SecurityHeadersListener implements EventSubscriberInterface
{
    public function __construct(
        private CspNonceProvider $nonceProvider,
        private string $environment = 'prod',
        private bool $httpsRedirectEnabled = true,
    ) {
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 256],
            KernelEvents::RESPONSE => ['onKernelResponse', 0],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || 'prod' !== $this->environment || !$this->httpsRedirectEnabled) {
            return;
        }

        $request = $event->getRequest();

        if ($request->isSecure()) {
            return;
        }

        $query = $request->getQueryString();
        $target = 'https://'.$request->getHttpHost().$request->getBaseUrl().$request->getPathInfo();
        $target .= null !== $query && '' !== $query ? '?'.$query : '';

        $event->setResponse(new RedirectResponse($target, 308));
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $headers = $event->getResponse()->headers;
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $headers->set('Cross-Origin-Resource-Policy', 'same-origin');

        $nonce = $this->nonceProvider->getNonceForRequest($request);
        $headers->set('Content-Security-Policy', implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-".$nonce."'",
            "style-src 'self'",
            "img-src 'self' data:",
            "font-src 'self'",
            "connect-src 'self'",
            "form-action 'self'",
            "base-uri 'self'",
            "frame-ancestors 'none'",
            "object-src 'none'",
        ]));

        if ('prod' === $this->environment && $request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
    }
}
