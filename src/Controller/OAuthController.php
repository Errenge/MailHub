<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Account;
use App\Enum\AuthType;
use App\Repository\AccountRepository;
use App\Service\Account\AccountErrorMessageResolver;
use App\Service\OAuth\Exception\OAuthException;
use App\Service\OAuth\Exception\OAuthFlowException;
use App\Service\OAuth\OAuthFlowService;
use App\Service\OAuth\OAuthProvider;
use App\Service\OAuth\OAuthTokenService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class OAuthController extends AbstractController
{
    public function __construct(
        private readonly OAuthFlowService $oauthFlow,
        private readonly OAuthTokenService $tokens,
        private readonly AccountRepository $accounts,
        private readonly AccountErrorMessageResolver $errorMessages,
        private readonly TranslatorInterface $translator,
        #[Autowire(service: 'limiter.oauth_callback')]
        private readonly RateLimiterFactory $callbackLimiter,
    ) {
    }

    #[Route('/oauth/callback/{provider}', name: 'app_oauth_callback', methods: ['GET'])]
    public function callback(string $provider, Request $request): Response
    {
        $oauthProvider = OAuthProvider::tryFrom($provider) ?? throw $this->createNotFoundException();

        if (!$this->consumeRateLimit($request)) {
            return $this->redirectToRoute('app_accounts_index');
        }

        $state = $request->query->get('state');
        $code = $request->query->get('code');
        $error = $request->query->get('error');

        try {
            $result = $this->oauthFlow->completeAuthorization(
                $oauthProvider,
                \is_string($state) ? $state : '',
                \is_string($code) ? $code : null,
                \is_string($error) ? $error : null,
            );
            $account = $this->resolveAccount($oauthProvider, $result->accountId);
            $this->tokens->storeInitialTokens($account, $result->tokens);
        } catch (OAuthException $exception) {
            $reason = $this->errorMessages->resolve($exception->getErrorCode())
                ?? $this->translator->trans('account.error_codes.unknown');
            $this->addFlash('error', $this->translator->trans('account.oauth.flash.connect_failed', [
                '%reason%' => $reason,
            ]));

            return $this->redirectToRoute('app_accounts_index');
        }

        $this->addFlash('success', $this->translator->trans('account.oauth.flash.connected', [
            '%name%' => $account->getName(),
        ]));

        return $this->redirectToRoute('app_accounts_index');
    }

    private function resolveAccount(OAuthProvider $provider, ?string $accountId): Account
    {
        if (null === $accountId) {
            throw new OAuthFlowException('OAuth callback has no account reference.', 'OAUTH_INVALID_ACCOUNT');
        }

        $account = $this->accounts->findOneById($accountId);

        if (
            null === $account
            || AuthType::OAuth2 !== $account->getAuthType()
            || OAuthProvider::fromMailProvider($account->getProvider()) !== $provider
        ) {
            throw new OAuthFlowException('OAuth callback account does not match.', 'OAUTH_INVALID_ACCOUNT');
        }

        return $account;
    }

    private function consumeRateLimit(Request $request): bool
    {
        $userKey = $this->getUser()?->getUserIdentifier() ?? $request->getClientIp() ?? 'anonymous';

        if ($this->callbackLimiter->create('oauth-callback:'.$userKey)->consume(1)->isAccepted()) {
            return true;
        }

        $this->addFlash('error', $this->translator->trans('account.flash.rate_limited'));

        return false;
    }
}
