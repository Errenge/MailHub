<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use League\OAuth2\Client\Provider\GenericProvider;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class OAuthClientFactory
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private float $timeoutSeconds = 15.0,
    ) {
        if ($timeoutSeconds <= 0) {
            throw new \InvalidArgumentException('HTTP timeout must be positive.');
        }
    }

    public function create(OAuthProviderConfig $config): GenericProvider
    {
        return new GenericProvider([
            'clientId' => $config->clientId,
            'clientSecret' => $config->clientSecret,
            'redirectUri' => $config->redirectUri,
            'urlAuthorize' => $config->authorizeUrl,
            'urlAccessToken' => $config->tokenUrl,
            'urlResourceOwnerDetails' => $config->resourceOwnerUrl,
            'scopes' => $config->scopes,
            'scopeSeparator' => ' ',
            'pkceMethod' => GenericProvider::PKCE_METHOD_S256,
        ], [
            'httpClient' => new OAuthHttpClientAdapter($this->httpClient, $this->timeoutSeconds),
        ]);
    }
}
