<?php

declare(strict_types=1);

namespace App\Service\OAuth;

use App\Service\OAuth\Exception\OAuthStateException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Stores the pending OAuth2 state and PKCE verifier in the server-side session.
 * The entry is consumed on first callback attempt, regardless of outcome.
 */
final readonly class SessionOAuthStateStorage implements OAuthStateStorageInterface
{
    private const SESSION_KEY = 'mailhub.oauth.pending';
    private const MAX_PROVIDED_STATE_LENGTH = 512;

    public function __construct(
        private RequestStack $requestStack,
        private ClockInterface $clock,
        private int $ttlSeconds = 600,
    ) {
        if ($ttlSeconds < 1) {
            throw new \InvalidArgumentException('OAuth state TTL must be at least one second.');
        }
    }

    public function save(OAuthAuthorizationState $state): void
    {
        $this->requestStack->getSession()->set(self::SESSION_KEY, [
            'provider' => $state->provider->value,
            'state' => $state->state,
            'code_verifier' => $state->codeVerifier,
            'created_at' => $state->createdAt->getTimestamp(),
            'account_id' => $state->accountId,
        ]);
    }

    public function consume(OAuthProvider $provider, string $providedState): OAuthAuthorizationState
    {
        $session = $this->requestStack->getSession();
        $raw = $session->get(self::SESSION_KEY);
        $session->remove(self::SESSION_KEY);

        if (!\is_array($raw)) {
            throw new OAuthStateException('OAuth state is missing.', 'OAUTH_STATE_INVALID');
        }

        $storedProvider = $raw['provider'] ?? null;
        $storedState = $raw['state'] ?? null;
        $codeVerifier = $raw['code_verifier'] ?? null;
        $createdAt = $raw['created_at'] ?? null;
        $accountId = $raw['account_id'] ?? null;

        if (
            !\is_string($storedProvider)
            || !\is_string($storedState)
            || !\is_string($codeVerifier)
            || '' === $storedState
            || '' === $codeVerifier
            || !\is_int($createdAt)
            || (null !== $accountId && !\is_string($accountId))
        ) {
            throw new OAuthStateException('OAuth state is invalid.', 'OAUTH_STATE_INVALID');
        }

        if ($storedProvider !== $provider->value) {
            throw new OAuthStateException('OAuth state does not match the provider.', 'OAUTH_STATE_INVALID');
        }

        if (
            '' === $providedState
            || \strlen($providedState) > self::MAX_PROVIDED_STATE_LENGTH
            || !hash_equals($storedState, $providedState)
        ) {
            throw new OAuthStateException('OAuth state does not match.', 'OAUTH_STATE_INVALID');
        }

        if ($this->clock->now()->getTimestamp() > $createdAt + $this->ttlSeconds) {
            throw new OAuthStateException('OAuth state has expired.', 'OAUTH_STATE_EXPIRED');
        }

        return new OAuthAuthorizationState(
            provider: $provider,
            state: $storedState,
            codeVerifier: $codeVerifier,
            createdAt: new \DateTimeImmutable('@'.$createdAt),
            accountId: $accountId,
        );
    }
}
