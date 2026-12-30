<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\AccountStatus;
use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use App\Repository\AccountRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: AccountRepository::class)]
#[ORM\Table(name: 'account')]
class Account
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(length: 320)]
    private string $emailAddress;

    #[ORM\Column(length: 20, enumType: MailProvider::class)]
    private MailProvider $provider;

    #[ORM\Column(length: 255)]
    private string $imapHost;

    #[ORM\Column]
    private int $imapPort;

    #[ORM\Column(length: 16, enumType: TlsMode::class)]
    private TlsMode $imapTlsMode;

    #[ORM\Column(length: 255)]
    private string $smtpHost;

    #[ORM\Column]
    private int $smtpPort;

    #[ORM\Column(length: 16, enumType: TlsMode::class)]
    private TlsMode $smtpTlsMode;

    #[ORM\Column(length: 16, enumType: AuthType::class)]
    private AuthType $authType;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $encryptedPassword = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $encryptedAccessToken = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $encryptedRefreshToken = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $tokenExpiresAt = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $tokenRefreshFailureCount = 0;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $tokenRefreshRetryAt = null;

    #[ORM\Column(length: 20, enumType: AccountStatus::class)]
    private AccountStatus $status;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSyncedAt = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $lastSyncError = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        string $name,
        string $emailAddress,
        MailProvider $provider,
        string $imapHost,
        int $imapPort,
        TlsMode $imapTlsMode,
        string $smtpHost,
        int $smtpPort,
        TlsMode $smtpTlsMode,
        AuthType $authType = AuthType::Password,
        ?\DateTimeImmutable $createdAt = null,
    ) {
        $this->id = Uuid::v7();
        $this->setName($name);
        $this->setEmailAddress($emailAddress);
        $this->provider = $provider;
        $this->setImapHost($imapHost);
        $this->setImapPort($imapPort);
        $this->imapTlsMode = $imapTlsMode;
        $this->setSmtpHost($smtpHost);
        $this->setSmtpPort($smtpPort);
        $this->smtpTlsMode = $smtpTlsMode;
        $this->authType = $authType;
        $this->status = AccountStatus::Disconnected;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $trimmed = trim($name);

        if ('' === $trimmed || mb_strlen($trimmed) > 255) {
            throw new \InvalidArgumentException('Account name must be between 1 and 255 characters.');
        }

        $this->name = $trimmed;
        $this->touch();
    }

    public function getEmailAddress(): string
    {
        return $this->emailAddress;
    }

    public function setEmailAddress(string $emailAddress): void
    {
        $trimmed = trim($emailAddress);

        if (\strlen($trimmed) > 320 || false === filter_var($trimmed, \FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Email address is invalid.');
        }

        $this->emailAddress = $trimmed;
        $this->touch();
    }

    public function getProvider(): MailProvider
    {
        return $this->provider;
    }

    public function setProvider(MailProvider $provider): void
    {
        $this->provider = $provider;
        $this->touch();
    }

    public function getImapHost(): string
    {
        return $this->imapHost;
    }

    public function setImapHost(string $imapHost): void
    {
        $this->imapHost = $this->validateHost($imapHost, 'IMAP host');
        $this->touch();
    }

    public function getImapPort(): int
    {
        return $this->imapPort;
    }

    public function setImapPort(int $imapPort): void
    {
        $this->imapPort = $this->validatePort($imapPort, 'IMAP port');
        $this->touch();
    }

    public function getImapTlsMode(): TlsMode
    {
        return $this->imapTlsMode;
    }

    public function setImapTlsMode(TlsMode $imapTlsMode): void
    {
        $this->imapTlsMode = $imapTlsMode;
        $this->touch();
    }

    public function getSmtpHost(): string
    {
        return $this->smtpHost;
    }

    public function setSmtpHost(string $smtpHost): void
    {
        $this->smtpHost = $this->validateHost($smtpHost, 'SMTP host');
        $this->touch();
    }

    public function getSmtpPort(): int
    {
        return $this->smtpPort;
    }

    public function setSmtpPort(int $smtpPort): void
    {
        $this->smtpPort = $this->validatePort($smtpPort, 'SMTP port');
        $this->touch();
    }

    public function getSmtpTlsMode(): TlsMode
    {
        return $this->smtpTlsMode;
    }

    public function setSmtpTlsMode(TlsMode $smtpTlsMode): void
    {
        $this->smtpTlsMode = $smtpTlsMode;
        $this->touch();
    }

    public function getAuthType(): AuthType
    {
        return $this->authType;
    }

    public function setAuthType(AuthType $authType): void
    {
        if ($this->authType !== $authType) {
            $this->authType = $authType;
            $this->clearCredentials();
        }

        $this->touch();
    }

    public function getEncryptedPassword(): ?string
    {
        return $this->encryptedPassword;
    }

    public function setEncryptedPassword(?string $encryptedPassword): void
    {
        $this->encryptedPassword = $encryptedPassword;
        $this->touch();
    }

    public function getEncryptedAccessToken(): ?string
    {
        return $this->encryptedAccessToken;
    }

    public function setEncryptedAccessToken(?string $encryptedAccessToken): void
    {
        $this->encryptedAccessToken = $encryptedAccessToken;
        $this->touch();
    }

    public function getEncryptedRefreshToken(): ?string
    {
        return $this->encryptedRefreshToken;
    }

    public function setEncryptedRefreshToken(?string $encryptedRefreshToken): void
    {
        $this->encryptedRefreshToken = $encryptedRefreshToken;
        $this->touch();
    }

    public function getTokenExpiresAt(): ?\DateTimeImmutable
    {
        return $this->tokenExpiresAt;
    }

    public function setTokenExpiresAt(?\DateTimeImmutable $tokenExpiresAt): void
    {
        $this->tokenExpiresAt = $tokenExpiresAt;
        $this->touch();
    }

    public function getTokenRefreshFailureCount(): int
    {
        return $this->tokenRefreshFailureCount;
    }

    public function setTokenRefreshFailureCount(int $tokenRefreshFailureCount): void
    {
        if ($tokenRefreshFailureCount < 0) {
            throw new \InvalidArgumentException('Token refresh failure count must not be negative.');
        }

        $this->tokenRefreshFailureCount = $tokenRefreshFailureCount;
        $this->touch();
    }

    public function getTokenRefreshRetryAt(): ?\DateTimeImmutable
    {
        return $this->tokenRefreshRetryAt;
    }

    public function setTokenRefreshRetryAt(?\DateTimeImmutable $tokenRefreshRetryAt): void
    {
        $this->tokenRefreshRetryAt = $tokenRefreshRetryAt;
        $this->touch();
    }

    public function getStatus(): AccountStatus
    {
        return $this->status;
    }

    public function setStatus(AccountStatus $status): void
    {
        $this->status = $status;
        $this->touch();
    }

    public function getLastSyncedAt(): ?\DateTimeImmutable
    {
        return $this->lastSyncedAt;
    }

    public function setLastSyncedAt(?\DateTimeImmutable $lastSyncedAt): void
    {
        $this->lastSyncedAt = $lastSyncedAt;
        $this->touch();
    }

    public function getLastSyncError(): ?string
    {
        return $this->lastSyncError;
    }

    public function setLastSyncError(?string $lastSyncError): void
    {
        if (null !== $lastSyncError && mb_strlen($lastSyncError) > 500) {
            $lastSyncError = mb_substr($lastSyncError, 0, 500);
        }

        $this->lastSyncError = $lastSyncError;
        $this->touch();
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function clearCredentials(): void
    {
        $this->encryptedPassword = null;
        $this->encryptedAccessToken = null;
        $this->encryptedRefreshToken = null;
        $this->tokenExpiresAt = null;
        $this->tokenRefreshFailureCount = 0;
        $this->tokenRefreshRetryAt = null;
        $this->touch();
    }

    public function hasOAuthTokens(): bool
    {
        return (null !== $this->encryptedAccessToken && '' !== $this->encryptedAccessToken)
            || (null !== $this->encryptedRefreshToken && '' !== $this->encryptedRefreshToken);
    }

    public function __toString(): string
    {
        return \sprintf('%s <%s>', $this->name, $this->emailAddress);
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'name' => $this->name,
            'emailAddress' => $this->emailAddress,
            'provider' => $this->provider->value,
            'status' => $this->status->value,
        ];
    }

    private function validateHost(string $host, string $label): string
    {
        $trimmed = trim($host);

        if ('' === $trimmed || \strlen($trimmed) > 255 || 1 === preg_match('/[\s\x00-\x1F\x7F]/', $trimmed)) {
            throw new \InvalidArgumentException(\sprintf('%s is invalid.', $label));
        }

        return $trimmed;
    }

    private function validatePort(int $port, string $label): int
    {
        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException(\sprintf('%s must be between 1 and 65535.', $label));
        }

        return $port;
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
