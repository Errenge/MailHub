<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

/**
 * Redirects users without configured 2FA into the mandatory setup flow and
 * sends users with 2FA to the bundle's verification form.
 */
final readonly class TwoFactorSetupSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    public function __construct(
        private RouterInterface $router,
    ) {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): Response
    {
        if ($token instanceof TwoFactorTokenInterface) {
            return new RedirectResponse($this->router->generate('2fa_login'));
        }

        $user = $token->getUser();

        if ($user instanceof User && !$user->isTwoFactorEnabled()) {
            return new RedirectResponse($this->router->generate('app_two_factor_setup'));
        }

        return new RedirectResponse($this->router->generate('app_home'));
    }
}
