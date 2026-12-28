<?php

declare(strict_types=1);

namespace App\Service\Account;

use App\Entity\Account;
use App\Enum\AuthType;
use App\Form\AccountFormData;
use App\Repository\AttachmentRepository;
use App\Service\Crypto\EncryptionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class AccountService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EncryptionService $encryption,
        private AttachmentRepository $attachments,
        #[Autowire('%kernel.project_dir%/var/attachments')]
        private string $attachmentsDirectory,
    ) {
    }

    public function create(AccountFormData $data): Account
    {
        if ('' === trim($data->password)) {
            throw new \InvalidArgumentException('Password must not be empty.');
        }

        $account = new Account(
            name: $data->name,
            emailAddress: $data->emailAddress,
            provider: $data->provider ?? throw new \InvalidArgumentException('Provider is required.'),
            imapHost: $data->imapHost,
            imapPort: $data->imapPort ?? throw new \InvalidArgumentException('IMAP port is required.'),
            imapTlsMode: $data->imapTlsMode ?? throw new \InvalidArgumentException('IMAP TLS mode is required.'),
            smtpHost: $data->smtpHost,
            smtpPort: $data->smtpPort ?? throw new \InvalidArgumentException('SMTP port is required.'),
            smtpTlsMode: $data->smtpTlsMode ?? throw new \InvalidArgumentException('SMTP TLS mode is required.'),
            authType: AuthType::Password,
        );
        $account->setEncryptedPassword($this->encryption->encrypt($data->password));

        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    public function update(Account $account, AccountFormData $data): void
    {
        $account->setName($data->name);
        $account->setEmailAddress($data->emailAddress);
        $account->setProvider($data->provider ?? throw new \InvalidArgumentException('Provider is required.'));
        $account->setImapHost($data->imapHost);
        $account->setImapPort($data->imapPort ?? throw new \InvalidArgumentException('IMAP port is required.'));
        $account->setImapTlsMode($data->imapTlsMode ?? throw new \InvalidArgumentException('IMAP TLS mode is required.'));
        $account->setSmtpHost($data->smtpHost);
        $account->setSmtpPort($data->smtpPort ?? throw new \InvalidArgumentException('SMTP port is required.'));
        $account->setSmtpTlsMode($data->smtpTlsMode ?? throw new \InvalidArgumentException('SMTP TLS mode is required.'));

        if (!$data->keepCredentials) {
            if ('' === trim($data->password)) {
                throw new \InvalidArgumentException('Password must not be empty when credentials are changed.');
            }

            $account->setEncryptedPassword($this->encryption->encrypt($data->password));
        }

        $this->entityManager->flush();
    }

    public function delete(Account $account): void
    {
        $storagePaths = $this->attachments->findStoragePathsByAccount($account);

        $this->entityManager->remove($account);
        $this->entityManager->flush();

        foreach ($storagePaths as $storagePath) {
            $this->deleteAttachmentFile($storagePath);
        }
    }

    private function deleteAttachmentFile(string $storagePath): void
    {
        $relativePath = str_replace('\\', '/', $storagePath);

        if ('' === $relativePath
            || str_contains($relativePath, "\0")
            || str_starts_with($relativePath, '/')
            || 1 === preg_match('#(^|/)\.\.(/|$)#', $relativePath)
        ) {
            return;
        }

        $baseDirectory = rtrim($this->attachmentsDirectory, '/\\');
        $fullPath = $baseDirectory.\DIRECTORY_SEPARATOR.str_replace('/', \DIRECTORY_SEPARATOR, $relativePath);
        $realBase = realpath($baseDirectory);
        $realDirectory = realpath(\dirname($fullPath));

        if (false === $realBase || false === $realDirectory) {
            return;
        }

        $basePrefix = rtrim($realBase, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR;

        if (!str_starts_with($realDirectory.\DIRECTORY_SEPARATOR, $basePrefix)) {
            return;
        }

        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }
}
