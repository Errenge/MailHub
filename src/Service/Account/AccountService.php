<?php

declare(strict_types=1);

namespace App\Service\Account;

use App\Entity\Account;
use App\Enum\AccountStatus;
use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Form\AccountFormData;
use App\Repository\AttachmentRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Crypto\EncryptionService;
use Doctrine\ORM\EntityManagerInterface;

final readonly class AccountService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EncryptionService $encryption,
        private AttachmentRepository $attachments,
        private AttachmentStorage $attachmentStorage,
    ) {
    }

    public function create(AccountFormData $data): Account
    {
        $provider = $data->provider ?? throw new \InvalidArgumentException('Provider is required.');
        $authType = $data->authType ?? throw new \InvalidArgumentException('Auth type is required.');

        if (AuthType::OAuth2 === $authType && !$provider->supportsOAuth2()) {
            throw new \InvalidArgumentException('Provider does not support OAuth2.');
        }

        if (AuthType::Password === $authType && MailProvider::Outlook === $provider) {
            throw new \InvalidArgumentException('Outlook requires OAuth2 authentication.');
        }

        if (AuthType::Password === $authType && '' === trim($data->password)) {
            throw new \InvalidArgumentException('Password must not be empty.');
        }

        $account = new Account(
            name: $data->name,
            emailAddress: $data->emailAddress,
            provider: $provider,
            imapHost: $data->imapHost,
            imapPort: $data->imapPort ?? throw new \InvalidArgumentException('IMAP port is required.'),
            imapTlsMode: $data->imapTlsMode ?? throw new \InvalidArgumentException('IMAP TLS mode is required.'),
            smtpHost: $data->smtpHost,
            smtpPort: $data->smtpPort ?? throw new \InvalidArgumentException('SMTP port is required.'),
            smtpTlsMode: $data->smtpTlsMode ?? throw new \InvalidArgumentException('SMTP TLS mode is required.'),
            authType: $authType,
        );

        if (AuthType::Password === $authType) {
            $account->setEncryptedPassword($this->encryption->encrypt($data->password));
        }

        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    public function update(Account $account, AccountFormData $data): void
    {
        $provider = $data->provider ?? throw new \InvalidArgumentException('Provider is required.');
        $authType = $data->authType ?? throw new \InvalidArgumentException('Auth type is required.');

        if (AuthType::OAuth2 === $authType && !$provider->supportsOAuth2()) {
            throw new \InvalidArgumentException('Provider does not support OAuth2.');
        }

        if (AuthType::Password === $authType && MailProvider::Outlook === $provider) {
            throw new \InvalidArgumentException('Outlook requires OAuth2 authentication.');
        }

        $previousAuthType = $account->getAuthType();
        $previousProvider = $account->getProvider();

        $account->setName($data->name);
        $account->setEmailAddress($data->emailAddress);
        $account->setProvider($provider);
        $account->setAuthType($authType);

        if ($previousProvider !== $provider && AuthType::OAuth2 === $authType) {
            $account->clearCredentials();
        }

        $credentialsReset = $previousAuthType !== $authType || ($previousProvider !== $provider && AuthType::OAuth2 === $authType);

        $account->setImapHost($data->imapHost);
        $account->setImapPort($data->imapPort ?? throw new \InvalidArgumentException('IMAP port is required.'));
        $account->setImapTlsMode($data->imapTlsMode ?? throw new \InvalidArgumentException('IMAP TLS mode is required.'));
        $account->setSmtpHost($data->smtpHost);
        $account->setSmtpPort($data->smtpPort ?? throw new \InvalidArgumentException('SMTP port is required.'));
        $account->setSmtpTlsMode($data->smtpTlsMode ?? throw new \InvalidArgumentException('SMTP TLS mode is required.'));

        if (AuthType::Password === $authType) {
            $hasStoredPassword = null !== $account->getEncryptedPassword() && '' !== $account->getEncryptedPassword();

            if (!$data->keepCredentials || !$hasStoredPassword) {
                if ('' === trim($data->password)) {
                    throw new \InvalidArgumentException('Password must not be empty when credentials are changed.');
                }

                $account->setEncryptedPassword($this->encryption->encrypt($data->password));
            }
        } else {
            $account->setEncryptedPassword(null);
        }

        if ($credentialsReset) {
            $account->setStatus(AccountStatus::Disconnected);
            $account->setLastSyncError(null);
        }

        $this->entityManager->flush();
    }

    public function disconnect(Account $account): void
    {
        $account->clearCredentials();
        $account->setStatus(AccountStatus::Disconnected);
        $account->setLastSyncError(null);
        $this->entityManager->flush();
    }

    public function delete(Account $account): void
    {
        $storagePaths = $this->attachments->findStoragePathsByAccount($account);

        $this->entityManager->remove($account);
        $this->entityManager->flush();

        foreach ($storagePaths as $storagePath) {
            $this->attachmentStorage->delete($storagePath);
        }
    }
}
