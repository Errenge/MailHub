<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Adapts Symfony HttpClient to the Guzzle client contract expected by
 * league/oauth2-client. Keeps TLS verification at Symfony defaults, disables
 * redirects for token requests, and is mockable in tests via MockHttpClient.
 */
final readonly class OAuthHttpClientAdapter implements ClientInterface
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private float $timeoutSeconds = 15.0,
    ) {
        if ($timeoutSeconds <= 0) {
            throw new \InvalidArgumentException('HTTP timeout must be positive.');
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    public function send(RequestInterface $request, array $options = []): ResponseInterface
    {
        $headers = [];

        foreach ($request->getHeaders() as $name => $values) {
            $headers[$name] = $values;
        }

        $response = $this->httpClient->request($request->getMethod(), (string) $request->getUri(), [
            'headers' => $headers,
            'body' => (string) $request->getBody(),
            'timeout' => $this->timeoutSeconds,
            'max_duration' => $this->timeoutSeconds,
            'max_redirects' => 0,
            'verify_peer' => true,
            'verify_peer_name' => true,
        ]);

        $protocol = $response->getInfo('http_version');

        return new Response(
            $response->getStatusCode(),
            $response->getHeaders(false),
            $response->getContent(false),
            \is_string($protocol) && '' !== $protocol ? $protocol : '1.1',
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    public function sendAsync(RequestInterface $request, array $options = []): PromiseInterface
    {
        throw new \LogicException('Asynchronous OAuth HTTP requests are not supported.');
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, $uri, array $options = []): ResponseInterface
    {
        $headers = [];

        if (isset($options['headers']) && \is_array($options['headers'])) {
            foreach ($options['headers'] as $name => $value) {
                if (!\is_string($name)) {
                    continue;
                }

                if (\is_string($value)) {
                    $headers[$name] = $value;
                    continue;
                }

                if (\is_array($value)) {
                    $stringValues = [];

                    foreach ($value as $item) {
                        if (!\is_string($item)) {
                            continue 2;
                        }

                        $stringValues[] = $item;
                    }

                    $headers[$name] = $stringValues;
                }
            }
        }

        $body = null;

        if (isset($options['body']) && \is_string($options['body'])) {
            $body = $options['body'];
        }

        return $this->send(new Request($method, $uri, $headers, $body), $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    public function requestAsync(string $method, $uri, array $options = []): PromiseInterface
    {
        throw new \LogicException('Asynchronous OAuth HTTP requests are not supported.');
    }
}
