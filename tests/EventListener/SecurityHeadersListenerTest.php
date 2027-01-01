<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\EventListener\SecurityHeadersListener;
use App\Security\CspNonceProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class SecurityHeadersListenerTest extends TestCase
{
    public function testAddsSecurityHeadersAndNonceBasedCsp(): void
    {
        $request = Request::create('http://example.com/login');
        $provider = $this->createNonceProvider($request);
        $listener = new SecurityHeadersListener($provider, 'dev');
        $response = new Response('ok');

        $listener->onKernelResponse($this->responseEvent($request, $response));

        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame('DENY', $response->headers->get('X-Frame-Options'));
        self::assertSame('strict-origin-when-cross-origin', $response->headers->get('Referrer-Policy'));
        self::assertSame('camera=(), microphone=(), geolocation=(), payment=()', $response->headers->get('Permissions-Policy'));
        self::assertSame('same-origin', $response->headers->get('Cross-Origin-Opener-Policy'));
        self::assertSame('same-origin', $response->headers->get('Cross-Origin-Resource-Policy'));
        self::assertNull($response->headers->get('Strict-Transport-Security'));

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $nonce = $provider->getNonceForRequest($request);
        self::assertStringContainsString("default-src 'self'", $csp);
        self::assertStringContainsString("script-src 'self' 'nonce-".$nonce."'", $csp);
        self::assertStringContainsString("style-src 'self'", $csp);
        self::assertStringContainsString("img-src 'self' data:", $csp);
        self::assertStringContainsString("font-src 'self'", $csp);
        self::assertStringContainsString("connect-src 'self'", $csp);
        self::assertStringContainsString("form-action 'self'", $csp);
        self::assertStringContainsString("base-uri 'self'", $csp);
        self::assertStringContainsString("frame-ancestors 'none'", $csp);
        self::assertStringContainsString("object-src 'none'", $csp);
        self::assertStringNotContainsString("'unsafe-inline'", $csp);
        self::assertStringNotContainsString("'unsafe-eval'", $csp);
    }

    public function testNonceIsStablePerRequestAndUniqueAcrossRequests(): void
    {
        $requestStack = new RequestStack();
        $provider = new CspNonceProvider($requestStack);
        $firstRequest = Request::create('http://example.com/');
        $secondRequest = Request::create('http://example.com/');

        self::assertSame($provider->getNonceForRequest($firstRequest), $provider->getNonceForRequest($firstRequest));
        self::assertNotSame($provider->getNonceForRequest($firstRequest), $provider->getNonceForRequest($secondRequest));

        $requestStack->push($firstRequest);
        self::assertSame($provider->getNonceForRequest($firstRequest), $provider->getNonce());
        $requestStack->pop();
        self::assertSame('', $provider->getNonce());
    }

    public function testProdRedirectsHttpRequestsToHttps(): void
    {
        $request = Request::create('http://example.com/messages/1?folder=2');
        $provider = $this->createNonceProvider($request);
        $listener = new SecurityHeadersListener($provider, 'prod');
        $event = new RequestEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST);

        $listener->onKernelRequest($event);

        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(308, $response->getStatusCode());
        self::assertSame('https://example.com/messages/1?folder=2', $response->headers->get('Location'));
    }

    public function testDevDoesNotRedirectHttpRequests(): void
    {
        $request = Request::create('http://example.com/messages/1');
        $provider = $this->createNonceProvider($request);
        $listener = new SecurityHeadersListener($provider, 'dev');
        $event = new RequestEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST);

        $listener->onKernelRequest($event);

        self::assertNull($event->getResponse());
    }

    public function testProdCanDisableHttpsRedirectForTailnetOnlyHttp(): void
    {
        $request = Request::create('http://example.com/messages/1');
        $provider = $this->createNonceProvider($request);
        $listener = new SecurityHeadersListener($provider, 'prod', false);
        $event = new RequestEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST);

        $listener->onKernelRequest($event);

        self::assertNull($event->getResponse());
        $response = new Response('ok');
        $listener->onKernelResponse($this->responseEvent($request, $response));
        self::assertNull($response->headers->get('Strict-Transport-Security'));
    }

    public function testProdSendsHstsOnlyOverHttps(): void
    {
        $httpsRequest = Request::create('https://example.com/messages/1');
        $httpsProvider = $this->createNonceProvider($httpsRequest);
        $listener = new SecurityHeadersListener($httpsProvider, 'prod');
        $httpsResponse = new Response('ok');

        $requestEvent = new RequestEvent($this->kernel(), $httpsRequest, HttpKernelInterface::MAIN_REQUEST);
        $listener->onKernelRequest($requestEvent);
        self::assertNull($requestEvent->getResponse());

        $listener->onKernelResponse($this->responseEvent($httpsRequest, $httpsResponse));
        self::assertSame('max-age=31536000; includeSubDomains', $httpsResponse->headers->get('Strict-Transport-Security'));

        $devRequest = Request::create('https://example.com/messages/1');
        $devProvider = $this->createNonceProvider($devRequest);
        $devListener = new SecurityHeadersListener($devProvider, 'dev');
        $devResponse = new Response('ok');
        $devListener->onKernelResponse($this->responseEvent($devRequest, $devResponse));
        self::assertNull($devResponse->headers->get('Strict-Transport-Security'));
    }

    private function createNonceProvider(Request $request): CspNonceProvider
    {
        $requestStack = new RequestStack();
        $requestStack->push($request);

        return new CspNonceProvider($requestStack);
    }

    private function responseEvent(Request $request, Response $response): ResponseEvent
    {
        return new ResponseEvent($this->kernel(), $request, HttpKernelInterface::MAIN_REQUEST, $response);
    }

    private function kernel(): HttpKernelInterface
    {
        return new class implements HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
            {
                return new Response();
            }
        };
    }
}
