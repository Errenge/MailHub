<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Account;
use App\Enum\AuthType;
use App\Form\AccountFormData;
use App\Form\AccountFormType;
use App\Message\SyncAccountMessage;
use App\Repository\AccountRepository;
use App\Service\Account\AccountConnectionTester;
use App\Service\Account\AccountErrorMessageResolver;
use App\Service\Account\AccountService;
use App\Service\Folder\FolderTreeBuilder;
use App\Service\Imap\Exception\ImapException;
use App\Service\OAuth\Exception\OAuthException;
use App\Service\OAuth\OAuthFlowService;
use App\Service\OAuth\OAuthProvider;
use App\Service\OAuth\OAuthProviderConfigProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AccountController extends AbstractController
{
    public function __construct(
        private readonly AccountRepository $accounts,
        private readonly AccountService $accountService,
        private readonly AccountConnectionTester $connectionTester,
        private readonly AccountErrorMessageResolver $errorMessages,
        private readonly FolderTreeBuilder $folderTree,
        private readonly OAuthFlowService $oauthFlow,
        private readonly OAuthProviderConfigProvider $oauthConfigs,
        private readonly MessageBusInterface $bus,
        private readonly TranslatorInterface $translator,
        #[Autowire(service: 'limiter.account_test')]
        private readonly RateLimiterFactory $accountTestLimiter,
        #[Autowire(service: 'limiter.account_actions')]
        private readonly RateLimiterFactory $accountActionLimiter,
    ) {
    }

    #[Route('/accounts', name: 'app_accounts_index', methods: ['GET'])]
    public function index(): Response
    {
        $items = [];

        foreach ($this->accounts->findAllOrderedByName() as $account) {
            $oauthProvider = AuthType::OAuth2 === $account->getAuthType()
                ? OAuthProvider::fromMailProvider($account->getProvider())
                : null;
            $items[] = [
                'account' => $account,
                'errorMessage' => $this->errorMessages->resolve($account->getLastSyncError()),
                'folders' => $this->folderTree->build($account),
                'canConnectOAuth' => null !== $oauthProvider,
                'oauthConfigured' => null !== $oauthProvider && $this->oauthConfigs->isConfigured($oauthProvider),
                'hasOAuthTokens' => $account->hasOAuthTokens(),
            ];
        }

        return $this->render('account/index.html.twig', [
            'accounts' => $items,
        ]);
    }

    #[Route('/accounts/new', name: 'app_account_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $data = new AccountFormData();
        $form = $this->createForm(AccountFormType::class, $data);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $account = $this->accountService->create($data);
            $this->addFlash('success', $this->translator->trans('account.flash.created', ['%name%' => $account->getName()]));

            return $this->redirectToRoute('app_accounts_index');
        }

        return $this->render('account/new.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route('/accounts/{id}/edit', name: 'app_account_edit', methods: ['GET', 'POST'])]
    public function edit(string $id, Request $request): Response
    {
        $account = $this->findAccount($id);
        $data = AccountFormData::fromAccount($account);
        $form = $this->createForm(AccountFormType::class, $data, ['is_edit' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->accountService->update($account, $data);
            $this->addFlash('success', $this->translator->trans('account.flash.updated', ['%name%' => $account->getName()]));

            return $this->redirectToRoute('app_accounts_index');
        }

        return $this->render('account/edit.html.twig', [
            'form' => $form,
            'account' => $account,
        ]);
    }

    #[Route('/accounts/{id}/test', name: 'app_account_test', methods: ['POST'])]
    public function test(string $id, Request $request): Response
    {
        $account = $this->findAccount($id);
        $this->assertValidCsrfToken($request, 'account_test_'.$account->getId()->toRfc4122());

        if (!$this->consumeRateLimit($this->accountTestLimiter, 'account-test', $request)) {
            return $this->redirectToRoute('app_accounts_index');
        }

        try {
            $folders = $this->connectionTester->test($account);
            $this->addFlash('success', $this->translator->trans('account.flash.test_success', [
                '%name%' => $account->getName(),
                '%count%' => \count($folders),
            ]));
        } catch (ImapException $exception) {
            $this->addFlash('error', $this->translator->trans('account.flash.test_failed', [
                '%name%' => $account->getName(),
                '%reason%' => $this->errorMessages->resolve($exception->getErrorCode()) ?? $this->translator->trans('account.error_codes.unknown'),
            ]));
        }

        return $this->redirectToRoute('app_accounts_index');
    }

    #[Route('/accounts/{id}/oauth/connect', name: 'app_account_oauth_connect', methods: ['POST'])]
    public function connectOAuth(string $id, Request $request): Response
    {
        $account = $this->findAccount($id);
        $this->assertValidCsrfToken($request, 'account_oauth_connect_'.$account->getId()->toRfc4122());

        if (!$this->consumeRateLimit($this->accountActionLimiter, 'account-actions', $request)) {
            return $this->redirectToRoute('app_accounts_index');
        }

        $provider = AuthType::OAuth2 === $account->getAuthType()
            ? OAuthProvider::fromMailProvider($account->getProvider())
            : null;

        if (null === $provider) {
            $this->addFlash('error', $this->translator->trans('account.error_codes.OAUTH_AUTH_TYPE_INVALID'));

            return $this->redirectToRoute('app_accounts_index');
        }

        try {
            $authorizationUrl = $this->oauthFlow->startAuthorization($provider, $account->getId()->toRfc4122());
        } catch (OAuthException $exception) {
            $this->addOAuthErrorFlash($exception);

            return $this->redirectToRoute('app_accounts_index');
        }

        return $this->redirect($authorizationUrl);
    }

    #[Route('/accounts/{id}/oauth/disconnect', name: 'app_account_oauth_disconnect', methods: ['POST'])]
    public function disconnectOAuth(string $id, Request $request): Response
    {
        $account = $this->findAccount($id);
        $this->assertValidCsrfToken($request, 'account_oauth_disconnect_'.$account->getId()->toRfc4122());

        if (!$this->consumeRateLimit($this->accountActionLimiter, 'account-actions', $request)) {
            return $this->redirectToRoute('app_accounts_index');
        }

        if (AuthType::OAuth2 !== $account->getAuthType()) {
            $this->addFlash('error', $this->translator->trans('account.error_codes.OAUTH_AUTH_TYPE_INVALID'));

            return $this->redirectToRoute('app_accounts_index');
        }

        $name = $account->getName();
        $this->accountService->disconnect($account);
        $this->addFlash('success', $this->translator->trans('account.oauth.flash.disconnected', ['%name%' => $name]));

        return $this->redirectToRoute('app_accounts_index');
    }

    #[Route('/accounts/{id}/sync', name: 'app_account_sync', methods: ['POST'])]
    public function sync(string $id, Request $request): Response
    {
        $account = $this->findAccount($id);
        $this->assertValidCsrfToken($request, 'account_sync_'.$account->getId()->toRfc4122());

        if (!$this->consumeRateLimit($this->accountActionLimiter, 'account-actions', $request)) {
            return $this->redirectToRoute('app_accounts_index');
        }

        $this->bus->dispatch(new SyncAccountMessage($account->getId()->toRfc4122()));
        $this->addFlash('success', $this->translator->trans('account.flash.sync_queued', ['%name%' => $account->getName()]));

        return $this->redirectToRoute('app_accounts_index');
    }

    #[Route('/accounts/{id}/delete', name: 'app_account_delete', methods: ['POST'])]
    public function delete(string $id, Request $request): Response
    {
        $account = $this->findAccount($id);
        $this->assertValidCsrfToken($request, 'account_delete_'.$account->getId()->toRfc4122());

        if (!$this->consumeRateLimit($this->accountActionLimiter, 'account-actions', $request)) {
            return $this->redirectToRoute('app_accounts_index');
        }

        $name = $account->getName();
        $this->accountService->delete($account);
        $this->addFlash('success', $this->translator->trans('account.flash.deleted', ['%name%' => $name]));

        return $this->redirectToRoute('app_accounts_index');
    }

    private function findAccount(string $id): Account
    {
        return $this->accounts->findOneById($id) ?? throw $this->createNotFoundException();
    }

    private function addOAuthErrorFlash(OAuthException $exception): void
    {
        $reason = $this->errorMessages->resolve($exception->getErrorCode());
        $this->addFlash('error', $this->translator->trans('account.oauth.flash.action_failed', [
            '%reason%' => $reason ?? $this->translator->trans('account.error_codes.unknown'),
        ]));
    }

    private function assertValidCsrfToken(Request $request, string $tokenId): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $request->request->getString('_csrf_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    private function consumeRateLimit(RateLimiterFactory $limiter, string $prefix, Request $request): bool
    {
        $userKey = $this->getUser()?->getUserIdentifier() ?? $request->getClientIp() ?? 'anonymous';

        if ($limiter->create($prefix.':'.$userKey)->consume(1)->isAccepted()) {
            return true;
        }

        $this->addFlash('error', $this->translator->trans('account.flash.rate_limited'));

        return false;
    }
}
