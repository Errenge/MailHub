<?php

declare(strict_types=1);

namespace App\Tests\Service\OAuth;

use App\Service\OAuth\OAuthHttpClientAdapter;
use App\Tests\Support\RecordingHttpClient;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;

final class OAuthHttpClientAdapterTest extends TestCase
{
    public function testSendsRequestViaSymfonyHttpClientWithTimeoutAndNoRedirects(): void
    {
        $http = new RecordingHttpClient();
        $http->queueJson(201, ['ok' => true]);
        $adapter = new OAuthHttpClientAdapter($http, 12.5);

        $response = $adapter->send(new Request(
            'POST',
            'https://oauth.example.test/token',
            ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'],
            'grant_type=refresh_token&refresh_token=value',
        ));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('{"ok":true}', (string) $response->getBody());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));

        self::assertCount(1, $http->requests);
        $request = $http->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://oauth.example.test/token', $request['url']);
        self::assertSame(12.5, $request['options']['timeout'] ?? null);
        self::assertSame(12.5, $request['options']['max_duration'] ?? null);
        self::assertSame(0, $request['options']['max_redirects'] ?? null);
        self::assertSame('grant_type=refresh_token&refresh_token=value', $request['options']['body'] ?? null);
        self::assertSame([
            'Host' => ['oauth.example.test'],
            'Content-Type' => ['application/x-www-form-urlencoded'],
            'Accept' => ['application/json'],
        ], $request['options']['headers'] ?? null);
        self::assertTrue($request['options']['verify_peer'] ?? null);
        self::assertTrue($request['options']['verify_peer_name'] ?? null);
    }

    public function testReturnsErrorResponsesWithoutThrowingSoOAuthLayerCanParseErrors(): void
    {
        $http = new RecordingHttpClient();
        $http->queueJson(400, ['error' => 'invalid_grant']);
        $adapter = new OAuthHttpClientAdapter($http);

        $response = $adapter->send(new Request('POST', 'https://oauth.example.test/token', [], 'a=b'));

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('{"error":"invalid_grant"}', (string) $response->getBody());
    }

    public function testTransportFailuresPropagate(): void
    {
        $http = new RecordingHttpClient();
        $http->queueThrowable(new \RuntimeException('Could not resolve host'));
        $adapter = new OAuthHttpClientAdapter($http);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Could not resolve host');
        $adapter->send(new Request('POST', 'https://oauth.example.test/token'));
    }

    public function testRequestHelperBuildsPsrRequest(): void
    {
        $http = new RecordingHttpClient();
        $http->queueJson(200, ['ok' => true]);
        $adapter = new OAuthHttpClientAdapter($http);

        $response = $adapter->request('POST', 'https://oauth.example.test/token', [
            'headers' => ['Content-Type' => 'application/json'],
            'body' => '{}',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{}', $http->requests[0]['options']['body'] ?? null);
        self::assertSame([
            'Host' => ['oauth.example.test'],
            'Content-Type' => ['application/json'],
        ], $http->requests[0]['options']['headers'] ?? null);
    }

    public function testAsyncMethodsAreNotSupported(): void
    {
        $adapter = new OAuthHttpClientAdapter(new RecordingHttpClient());

        try {
            $adapter->sendAsync(new Request('POST', 'https://oauth.example.test/token'));
            self::fail('Expected async send to be unsupported.');
        } catch (\LogicException) {
        }

        $this->expectException(\LogicException::class);
        $adapter->requestAsync('POST', 'https://oauth.example.test/token');
    }

    public function testRejectsNonPositiveTimeout(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new OAuthHttpClientAdapter(new RecordingHttpClient(), 0.0);
    }
}
