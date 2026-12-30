<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

final class RecordingHttpClient implements HttpClientInterface
{
    /**
     * @var list<array{method: string, url: string, options: array<string, mixed>}>
     */
    public array $requests = [];

    /**
     * @var list<array{status: int, body: string, headers: array<string, string>}|\Throwable>
     */
    private array $responses = [];

    /**
     * @param array<string, mixed> $payload
     */
    public function queueJson(int $status, array $payload): void
    {
        $this->responses[] = [
            'status' => $status,
            'body' => (string) json_encode($payload, \JSON_THROW_ON_ERROR),
            'headers' => ['content-type' => 'application/json'],
        ];
    }

    public function queueThrowable(\Throwable $throwable): void
    {
        $this->responses[] = $throwable;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
        $next = array_shift($this->responses) ?? throw new \LogicException('No queued HTTP response.');

        if ($next instanceof \Throwable) {
            throw $next;
        }

        $status = $next['status'];
        $body = $next['body'];
        $headers = $next['headers'];
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse($body, [
            'http_code' => $status,
            'response_headers' => $headers,
        ]));

        return $client->request($method, $url);
    }

    /**
     * @param ResponseInterface|iterable<ResponseInterface> $responses
     */
    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        throw new \LogicException('Streaming is not supported by the test HTTP client.');
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function lastRequestForm(): array
    {
        $last = $this->requests[array_key_last($this->requests)] ?? throw new \LogicException('No HTTP request recorded.');
        $body = $last['options']['body'] ?? '';

        if (\is_array($body)) {
            $parsed = $body;
        } else {
            $parsed = [];
            parse_str(\is_string($body) ? $body : '', $parsed);
        }

        $result = [];

        foreach ($parsed as $key => $value) {
            if (\is_string($key) && \is_string($value)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
