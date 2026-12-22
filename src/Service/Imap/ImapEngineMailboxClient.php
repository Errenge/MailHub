<?php

declare(strict_types=1);

namespace App\Service\Imap;

use App\Entity\Account;
use App\Enum\AuthType;
use App\Service\Crypto\EncryptionService;
use App\Service\Crypto\Exception\DecryptionFailedException;
use App\Service\Imap\Exception\ImapAuthenticationException;
use App\Service\Imap\Exception\ImapConnectionException;
use App\Service\Imap\Exception\ImapException;
use App\Service\Imap\Exception\ImapOperationException;
use DirectoryTree\ImapEngine\Exceptions\Exception as EngineException;
use DirectoryTree\ImapEngine\Exceptions\ImapCommandException;
use DirectoryTree\ImapEngine\Exceptions\ImapConnectionException as EngineConnectionException;

/**
 * Adapter around DirectoryTree ImapEngine.
 *
 * Wrapped exceptions may carry raw server responses as "previous"; never log,
 * serialize, or expose them. Only getMessage() and getErrorCode() are safe.
 */
final readonly class ImapEngineMailboxClient implements MailboxClientInterface
{
    public function __construct(
        private EncryptionService $encryption,
        private MailboxFactoryInterface $mailboxFactory,
    ) {
    }

    public function listFolders(Account $account): array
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

        $mailbox = $this->mailboxFactory->create($account, $password);

        try {
            try {
                $mailbox->connect();
            } catch (ImapCommandException $exception) {
                throw $this->mapConnectCommandException($exception);
            } catch (EngineConnectionException $exception) {
                throw new ImapConnectionException('Could not connect to the IMAP server.', 'IMAP_CONNECTION_FAILED', $exception);
            } catch (EngineException $exception) {
                throw new ImapConnectionException('Could not connect to the IMAP server.', 'IMAP_CONNECTION_FAILED', $exception);
            }

            try {
                $folders = $mailbox->folders()->get();
            } catch (EngineException $exception) {
                throw new ImapOperationException('Could not retrieve IMAP folders.', 'IMAP_FOLDER_LIST_FAILED', $exception);
            }
        } finally {
            $mailbox->disconnect();
        }

        $result = [];

        foreach ($folders as $folder) {
            $result[] = new RemoteFolder(
                path: $folder->path(),
                name: $folder->name(),
                delimiter: $folder->delimiter(),
                flags: array_values(array_map(static fn (string $flag): string => $flag, $folder->flags())),
            );
        }

        return $result;
    }

    private function mapConnectCommandException(ImapCommandException $exception): ImapException
    {
        $command = strtoupper($exception->command()->command());

        if (\in_array($command, ['LOGIN', 'AUTHENTICATE'], true)) {
            return new ImapAuthenticationException('IMAP authentication failed.', 'IMAP_AUTHENTICATION_FAILED', $exception);
        }

        if ('STARTTLS' === $command) {
            return new ImapConnectionException('Could not establish a secure IMAP connection.', 'IMAP_TLS_FAILED', $exception);
        }

        return new ImapConnectionException('Could not connect to the IMAP server.', 'IMAP_CONNECTION_FAILED', $exception);
    }
}
