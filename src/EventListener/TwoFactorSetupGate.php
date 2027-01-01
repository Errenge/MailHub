<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Dev\DevAccount;
use App\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Blocks all application routes until the authenticated user has completed
 * two-factor authentication setup. This is based purely on the persisted user
 * state, so sessions created before 2FA existed or after a CLI reset are
 * covered as well.
 */
final readonly class TwoFactorSetupGate implements EventSubscriberInterface
{
    private const array ALLOWED_ROUTES = [
        'app_two_factor_setup',
        'app_two_factor_setup_confirm',
        'app_two_factor_setup_backup_codes',
        'app_logout',
        'app_health',
        '_wdt',
        '_profiler',
    ];

    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private RouterInterface $router,
        #[Autowire('%kernel.environment%')]
        private string $environment = 'prod',
        #[Autowire('%env(bool:DEV_QUICK_LOGIN_ENABLED)%')]
        private bool $quickLoginEnabled = false,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $route = $request->attributes->get('_route');

        if (\is_string($route) && \in_array($route, self::ALLOWED_ROUTES, true)) {
            return;
        }

        $path = $request->getPathInfo();

        if (str_starts_with($path, '/assets/') || str_starts_with($path, '/_wdt/') || str_starts_with($path, '/_profiler/')) {
            return;
        }

        $token = $this->tokenStorage->getToken();

        if (
            null !== $token
            && $token->hasAttribute(DevAccount::QUICK_LOGIN_TOKEN_ATTRIBUTE)
            && true === $token->getAttribute(DevAccount::QUICK_LOGIN_TOKEN_ATTRIBUTE)
            && DevAccount::isQuickLoginEnabled($this->environment, $this->quickLoginEnabled)
        ) {
            return;
        }

        $user = $token?->getUser();

        if (!$user instanceof User || $user->isTwoFactorEnabled()) {
            return;
        }

        $event->setResponse(new RedirectResponse($this->router->generate('app_two_factor_setup')));
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        // After the firewall has loaded the token but before controllers run.
        return [KernelEvents::REQUEST => ['onKernelRequest', 0]];
    }
}
