<?php

declare(strict_types=1);

namespace App\Service\Imap;

use App\Dev\DevAccount;
use App\Entity\Account;
use App\Enum\AuthType;
use App\Service\Crypto\EncryptionService;
use App\Service\Crypto\Exception\DecryptionFailedException;
use App\Service\Imap\Exception\ImapAuthenticationException;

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
        // @phpstan-ignore notIdentical.alwaysFalse (future auth types such as OAuth2 need their own flow)
        if (AuthType::Password !== $account->getAuthType()) {
            throw new ImapAuthenticationException('Unsupported authentication type.', 'IMAP_AUTH_TYPE_UNSUPPORTED');
        }

        $encryptedPassword = $account->getEncryptedPassword();

        if (null === $encryptedPassword || '' === $encryptedPassword) {
            throw new ImapAuthenticationException('No credentials stored for this account.', 'IMAP_CREDENTIALS_MISSING');
        }

        try {
            $password = $this->encryption->decrypt($encryptedPassword);
        } catch (DecryptionFailedException $exception) {
            throw new ImapAuthenticationException('Stored credentials could not be decrypted.', 'IMAP_CREDENTIALS_INVALID', $exception);
        }

        $session = new ImapEngineMailboxSession($this->mailboxFactory->create($account, $password));

        if (DevAccount::isAllowedEnvironment($this->environment) && str_ends_with(strtolower($account->getEmailAddress()), '@mailhub.test')) {
            return new DemoMailboxSession($session);
        }

        return $session;
    }
}
