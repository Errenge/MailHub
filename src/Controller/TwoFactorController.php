<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Security\TwoFactorService;
use App\Service\Crypto\EncryptionService;
use App\Service\Crypto\Exception\DecryptionFailedException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class TwoFactorController extends AbstractController
{
    public const string SESSION_BACKUP_CODES = 'auth.two_factor_backup_codes';

    public function __construct(
        private readonly TwoFactorService $twoFactor,
        private readonly EncryptionService $encryption,
        private readonly TranslatorInterface $translator,
        #[Autowire(service: 'limiter.two_factor_setup')]
        private readonly RateLimiterFactory $setupLimiter,
    ) {
    }

    #[Route('/2fa/setup', name: 'app_two_factor_setup', methods: ['GET'])]
    public function setup(): Response
    {
        $user = $this->requireUser();

        if ($user->isTwoFactorEnabled()) {
            return $this->redirectToRoute('app_home');
        }

        $setup = $this->twoFactor->prepareSetup($user);

        $response = $this->render('security/2fa_setup.html.twig', [
            'qr_data_uri' => $setup['qr_data_uri'],
            'manual_secret' => trim(chunk_split($setup['secret'], 4, ' ')),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    #[Route('/2fa/setup/confirm', name: 'app_two_factor_setup_confirm', methods: ['POST'])]
    public function confirm(Request $request): Response
    {
        $user = $this->requireUser();

        if ($user->isTwoFactorEnabled()) {
            return $this->redirectToRoute('app_home');
        }

        if (!$this->isCsrfTokenValid('two_factor_setup', $request->request->getString('_csrf_token'))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }

        if (!$this->setupLimiter->create('two-factor-setup:'.$user->getId()->toRfc4122())->consume(1)->isAccepted()) {
            $this->addFlash('error', $this->translator->trans('two_factor.setup.rate_limited'));

            return $this->redirectToRoute('app_two_factor_setup');
        }

        $backupCodes = $this->twoFactor->confirmSetup($user, $request->request->getString('_auth_code'));

        if (null === $backupCodes) {
            $this->addFlash('error', $this->translator->trans('two_factor.invalid_code'));

            return $this->redirectToRoute('app_two_factor_setup');
        }

        $session = $request->getSession();
        // Keep the plaintext backup codes out of the server-side session file.
        $session->set(
            self::SESSION_BACKUP_CODES,
            $this->encryption->encrypt(json_encode($backupCodes, \JSON_THROW_ON_ERROR)),
        );

        return $this->redirectToRoute('app_two_factor_setup_backup_codes');
    }

    #[Route('/2fa/setup/backup-codes', name: 'app_two_factor_setup_backup_codes', methods: ['GET'])]
    public function backupCodes(Request $request): Response
    {
        $this->requireUser();

        $session = $request->getSession();
        $encryptedCodes = $session->get(self::SESSION_BACKUP_CODES);
        $session->remove(self::SESSION_BACKUP_CODES);

        $codes = null;

        if (\is_string($encryptedCodes) && '' !== $encryptedCodes) {
            try {
                $decoded = json_decode($this->encryption->decrypt($encryptedCodes), true, 512, \JSON_THROW_ON_ERROR);
                $codes = \is_array($decoded) ? $decoded : null;
            } catch (DecryptionFailedException|\JsonException) {
                $codes = null;
            }
        }

        if (!\is_array($codes) || [] === $codes) {
            return $this->redirectToRoute('app_home');
        }

        $response = $this->render('security/2fa_backup_codes.html.twig', [
            'backup_codes' => array_values(array_filter($codes, static fn (mixed $code): bool => \is_string($code))),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    private function requireUser(): User
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            throw new AccessDeniedHttpException('Authentication required.');
        }

        return $user;
    }
}
