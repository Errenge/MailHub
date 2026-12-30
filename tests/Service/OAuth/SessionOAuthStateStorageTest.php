<?php

declare(strict_types=1);

namespace App\Tests\Service\OAuth;

use App\Service\OAuth\Exception\OAuthStateException;
use App\Service\OAuth\OAuthAuthorizationState;
use App\Service\OAuth\OAuthProvider;
use App\Service\OAuth\SessionOAuthStateStorage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class SessionOAuthStateStorageTest extends TestCase
{
    private Session $session;
    private MockClock $clock;
    private SessionOAuthStateStorage $storage;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $request = Request::create('/');
        $request->setSession($this->session);
        $requestStack = new RequestStack();
        $requestStack->push($request);
        $this->clock = new MockClock('2026-12-30 12:00:00');
        $this->storage = new SessionOAuthStateStorage($requestStack, $this->clock, 600);
    }

    public function testSavesAndConsumesStateOnce(): void
    {
        $state = new OAuthAuthorizationState(
            provider: OAuthProvider::Google,
            state: 'state-value',
            codeVerifier: 'verifier-value',
            createdAt: $this->clock->now(),
            accountId: '01900000-0000-7000-8000-000000000001',
        );

        $this->storage->save($state);
        $consumed = $this->storage->consume(OAuthProvider::Google, 'state-value');

        self::assertSame(OAuthProvider::Google, $consumed->provider);
        self::assertSame('state-value', $consumed->state);
        self::assertSame('verifier-value', $consumed->codeVerifier);
        self::assertSame('01900000-0000-7000-8000-000000000001', $consumed->accountId);

        try {
            $this->storage->consume(OAuthProvider::Google, 'state-value');
            self::fail('Expected single-use state exception.');
        } catch (OAuthStateException $exception) {
            self::assertSame('OAUTH_STATE_INVALID', $exception->getErrorCode());
        }
    }

    public function testRejectsMissingState(): void
    {
        try {
            $this->storage->consume(OAuthProvider::Google, 'state-value');
            self::fail('Expected missing state exception.');
        } catch (OAuthStateException $exception) {
            self::assertSame('OAUTH_STATE_INVALID', $exception->getErrorCode());
        }
    }

    public function testRejectsMismatchedStateAndConsumesIt(): void
    {
        $this->storage->save($this->createState());
        $sessionBefore = (string) json_encode($this->session->all());

        try {
            $this->storage->consume(OAuthProvider::Google, 'wrong-state');
            self::fail('Expected state mismatch exception.');
        } catch (OAuthStateException $exception) {
            self::assertSame('OAUTH_STATE_INVALID', $exception->getErrorCode());
        }

        self::assertNotSame($sessionBefore, (string) json_encode($this->session->all()));

        try {
            $this->storage->consume(OAuthProvider::Google, 'state-value');
            self::fail('Expected consumed state exception.');
        } catch (OAuthStateException $exception) {
            self::assertSame('OAUTH_STATE_INVALID', $exception->getErrorCode());
        }
    }

    public function testRejectsProviderMismatch(): void
    {
        $this->storage->save($this->createState());

        try {
            $this->storage->consume(OAuthProvider::Microsoft, 'state-value');
            self::fail('Expected provider mismatch exception.');
        } catch (OAuthStateException $exception) {
            self::assertSame('OAUTH_STATE_INVALID', $exception->getErrorCode());
        }
    }

    public function testRejectsExpiredState(): void
    {
        $this->storage->save($this->createState());
        $this->clock->modify('+601 seconds');

        try {
            $this->storage->consume(OAuthProvider::Google, 'state-value');
            self::fail('Expected expired state exception.');
        } catch (OAuthStateException $exception) {
            self::assertSame('OAUTH_STATE_EXPIRED', $exception->getErrorCode());
        }
    }

    public function testRejectsEmptyProvidedStateAndConsumesStoredState(): void
    {
        $this->storage->save($this->createState());

        try {
            $this->storage->consume(OAuthProvider::Google, '');
            self::fail('Expected empty state exception.');
        } catch (OAuthStateException $exception) {
            self::assertSame('OAUTH_STATE_INVALID', $exception->getErrorCode());
        }
    }

    private function createState(): OAuthAuthorizationState
    {
        return new OAuthAuthorizationState(
            provider: OAuthProvider::Google,
            state: 'state-value',
            codeVerifier: 'verifier-value',
            createdAt: $this->clock->now(),
        );
    }
}
