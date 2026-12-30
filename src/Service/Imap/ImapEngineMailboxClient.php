<?php

declare(strict_types=1);

namespace App\Service\Imap;

use App\Dev\DevAccount;
use App\Entity\Account;
use App\Enum\AuthType;
use App\Service\Crypto\EncryptionService;
use App\Service\Crypto\Exception\DecryptionFailedException;
use App\Service\Imap\Exception\ImapAuthenticationException;
use App\Service\OAuth\Exception\OAuthException;
use App\Service\OAuth\OAuthAccessTokenProviderInterface;

/**
 * Adapter around DirectoryTree ImapEngine. Wrapped exceptions may carry raw
 * server responses as "previous"; never log, serialize, or expose them.
 */
final readonly class ImapEngineMailboxClient implements MailboxClientInterface
{
    public function __construct(
        private EncryptionService $encryption,
        private MailboxFactoryInterface $mailboxFactory,
        private string $environment = 'prod',
        private ?OAuthAccessTokenProviderInterface $oauthTokens = null,
    ) {
    }

    public function listFolders(Account $account): array
    {
        $session = $this->openSession($account);

        try {
            return $session->listFolders();
        } finally {
            $session->close();
        }
    }

    public function openSession(Account $account): MailboxSessionInterface
    {
        $credential = $this->resolveCredential($account);
        $session = new ImapEngineMailboxSession($this->mailboxFactory->create($account, $credential));

        if (
            AuthType::Password === $account->getAuthType()
            && DevAccount::isAllowedEnvironment($this->environment)
            && str_ends_with(strtolower($account->getEmailAddress()), '@mailhub.test')
        ) {
            return new DemoMailboxSession($session);
        }

        return $session;
    }

    private function resolveCredential(Account $account): string
    {
        if (AuthType::OAuth2 === $account->getAuthType()) {
            if (null === $this->oauthTokens) {
                throw new ImapAuthenticationException('OAuth authentication is not configured.', 'IMAP_AUTH_TYPE_UNSUPPORTED');
            }

            try {
                return $this->oauthTokens->getValidAccessToken($account);
            } catch (OAuthException $exception) {
                throw new ImapAuthenticationException('OAuth authentication failed.', $exception->getErrorCode(), $exception);
            }
        }

        $encryptedPassword = $account->getEncryptedPassword();

        if (null === $encryptedPassword || '' === $encryptedPassword) {
            throw new ImapAuthenticationException('No credentials stored for this account.', 'IMAP_CREDENTIALS_MISSING');
        }

        try {
            return $this->encryption->decrypt($encryptedPassword);
        } catch (DecryptionFailedException $exception) {
            throw new ImapAuthenticationException('Stored credentials could not be decrypted.', 'IMAP_CREDENTIALS_INVALID', $exception);
        }
    }
}
