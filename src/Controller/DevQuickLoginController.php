<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dev\DevAccount;
use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * One-click login for local development only (dev/test environments).
 */
final class DevQuickLoginController extends AbstractController
{
    public function __construct(
        private readonly Security $security,
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly TranslatorInterface $translator,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        #[Autowire('%env(bool:DEV_QUICK_LOGIN_ENABLED)%')]
        private readonly bool $quickLoginEnabled = false,
    ) {
    }

    #[Route('/dev/quick-login', name: 'app_dev_quick_login', methods: ['POST'])]
    public function login(Request $request): Response
    {
        if (!DevAccount::isQuickLoginEnabled($this->environment, $this->quickLoginEnabled)) {
            throw $this->createNotFoundException();
        }

        if (!$this->isCsrfTokenValid('dev_quick_login', $request->request->getString('_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        $user = $this->users->findOneByEmail(DevAccount::EMAIL);

        if (null !== $user && $user->isTwoFactorEnabled()) {
            throw new AccessDeniedHttpException('Quick login does not bypass two-factor authentication.');
        }

        if (null === $user) {
            $user = new User(DevAccount::EMAIL);
            $user->setPasswordHash($this->passwordHasher->hashPassword($user, bin2hex(random_bytes(32))));
            $this->entityManager->persist($user);
            $this->entityManager->flush();
        }

        $this->security->login($user, 'form_login', 'main');
        $this->addFlash('success', $this->translator->trans('dev.quick_login.success'));

        if (!$user->isTwoFactorEnabled()) {
            return $this->redirectToRoute('app_two_factor_setup');
        }

        return $this->redirectToRoute('app_home');
    }
}
