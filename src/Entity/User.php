<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Scheb\TwoFactorBundle\Model\BackupCodeInterface;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
#[ORM\UniqueConstraint(name: 'uniq_app_user_email', columns: ['email'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface, TwoFactorInterface, BackupCodeInterface, EquatableInterface
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\Column(length: 320)]
    private string $email;

    /**
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $roles;

    #[ORM\Column(length: 255)]
    private ?string $password = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $encryptedTotpSecret = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $twoFactorEnabledAt = null;

    /**
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $backupCodes = null;

    /**
     * Transient plaintext TOTP secret, hydrated by the postLoad listener and
     * never persisted or exposed in debug output.
     */
    private ?string $totpSecret = null;

    #[ORM\Column]
    private bool $active;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /**
     * @param list<string> $roles
     */
    public function __construct(
        string $email,
        ?string $passwordHash = null,
        array $roles = ['ROLE_ADMIN'],
        bool $active = true,
        ?\DateTimeImmutable $createdAt = null,
    ) {
        $this->id = Uuid::v7();
        $this->setEmail($email);
        $this->setRoles($roles);

        if (null !== $passwordHash) {
            $this->setPasswordHash($passwordHash);
        }

        $this->active = $active;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): void
    {
        $normalized = strtolower(trim($email));

        if (\strlen($normalized) > 320 || false === filter_var($normalized, \FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Email address is invalid.');
        }

        $this->email = $normalized;
        $this->touch();
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return array_values(array_unique([...$this->roles, 'ROLE_USER']));
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): void
    {
        $normalized = [];

        foreach ($roles as $role) {
            if (1 !== preg_match('/^ROLE_[A-Z0-9_]+$/', $role)) {
                throw new \InvalidArgumentException('Role names must follow the ROLE_* convention.');
            }

            $normalized[] = $role;
        }

        $this->roles = array_values(array_unique($normalized));
        $this->touch();
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPasswordHash(string $passwordHash): void
    {
        if ('' === $passwordHash) {
            throw new \InvalidArgumentException('Password hash must not be empty.');
        }

        if (\strlen($passwordHash) > 255) {
            throw new \InvalidArgumentException('Password hash must not exceed 255 characters.');
        }

        $this->password = $passwordHash;
        $this->touch();
    }

    public function getUserIdentifier(): string
    {
        if ('' === $this->email) {
            throw new \LogicException('User email address is not set.');
        }

        return $this->email;
    }

    public function eraseCredentials(): void
    {
        // No temporary plaintext credentials are stored on this entity.
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    /**
     * Security-relevant fields compared by the ContextListener when refreshing
     * a user from the session. The enabled state is included so that a CLI
     * reset invalidates existing sessions.
     */
    public function isEqualTo(UserInterface $user): bool
    {
        if (!$user instanceof self) {
            return false;
        }

        return $this->id->toRfc4122() === $user->id->toRfc4122()
            && $this->email === $user->email
            && $this->password === $user->password
            && $this->roles === $user->roles
            && $this->active === $user->active
            && $this->twoFactorEnabledAt?->getTimestamp() === $user->twoFactorEnabledAt?->getTimestamp();
    }

    /**
     * Excludes the transient plaintext TOTP secret and backup code hashes from
     * serialization; the security token stored in the session must not contain
     * them. The user is reloaded from the database on each request anyway.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'roles' => $this->roles,
            'password' => $this->password,
            'encryptedTotpSecret' => $this->encryptedTotpSecret,
            'twoFactorEnabledAt' => $this->twoFactorEnabledAt,
            'active' => $this->active,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }

    /**
     * Accepts both the current keys and the mangled private-property keys of
     * sessions serialized before the custom serialization was introduced.
     *
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $id = self::serializedValue($data, 'id');
        $email = self::serializedValue($data, 'email');
        $roles = self::serializedValue($data, 'roles');
        $password = self::serializedValue($data, 'password');
        $encryptedTotpSecret = self::serializedValue($data, 'encryptedTotpSecret');
        $twoFactorEnabledAt = self::serializedValue($data, 'twoFactorEnabledAt');
        $active = self::serializedValue($data, 'active');
        $createdAt = self::serializedValue($data, 'createdAt');
        $updatedAt = self::serializedValue($data, 'updatedAt');

        if (
            !$id instanceof Uuid
            || !\is_string($email)
            || !\is_array($roles)
            || !(null === $password || \is_string($password))
            || !(null === $encryptedTotpSecret || \is_string($encryptedTotpSecret))
            || !(null === $twoFactorEnabledAt || $twoFactorEnabledAt instanceof \DateTimeImmutable)
            || !\is_bool($active)
            || !$createdAt instanceof \DateTimeImmutable
            || !$updatedAt instanceof \DateTimeImmutable
        ) {
            // ContextListener discards tokens whose unserialize throws an
            // ErrorException with this code instead of failing the request.
            throw new \ErrorException('Invalid serialized user data.', 0x37313BC);
        }

        $roleList = [];

        foreach ($roles as $role) {
            if (!\is_string($role)) {
                throw new \ErrorException('Invalid serialized user roles.', 0x37313BC);
            }

            $roleList[] = $role;
        }

        $this->id = $id;
        $this->email = $email;
        $this->roles = $roleList;
        $this->password = $password;
        $this->encryptedTotpSecret = $encryptedTotpSecret;
        $this->twoFactorEnabledAt = $twoFactorEnabledAt;
        $this->active = $active;
        $this->createdAt = $createdAt;
        $this->updatedAt = $updatedAt;
        $this->totpSecret = null;
        $this->backupCodes = null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function serializedValue(array $data, string $key): mixed
    {
        if (\array_key_exists($key, $data)) {
            return $data[$key];
        }

        $legacyKey = "\0".self::class."\0".$key;

        return \array_key_exists($legacyKey, $data) ? $data[$legacyKey] : null;
    }

    public function isTotpAuthenticationEnabled(): bool
    {
        return null !== $this->twoFactorEnabledAt
            && null !== $this->encryptedTotpSecret
            && '' !== $this->encryptedTotpSecret;
    }

    public function isTwoFactorEnabled(): bool
    {
        return $this->isTotpAuthenticationEnabled();
    }

    public function getTotpAuthenticationUsername(): ?string
    {
        return $this->email;
    }

    public function getTotpAuthenticationConfiguration(): ?TotpConfigurationInterface
    {
        if (null === $this->totpSecret || '' === $this->totpSecret) {
            return null;
        }

        return new TotpConfiguration($this->totpSecret, TotpConfiguration::ALGORITHM_SHA1, 30, 6);
    }

    public function getEncryptedTotpSecret(): ?string
    {
        return $this->encryptedTotpSecret;
    }

    public function setEncryptedTotpSecret(?string $encryptedTotpSecret): void
    {
        $this->encryptedTotpSecret = $encryptedTotpSecret;
        $this->touch();
    }

    public function getDecryptedTotpSecret(): ?string
    {
        return $this->totpSecret;
    }

    public function setDecryptedTotpSecret(#[\SensitiveParameter] ?string $totpSecret): void
    {
        $this->totpSecret = $totpSecret;
    }

    public function getTwoFactorEnabledAt(): ?\DateTimeImmutable
    {
        return $this->twoFactorEnabledAt;
    }

    /**
     * @param list<string> $backupCodeHashes
     */
    public function enableTwoFactor(\DateTimeImmutable $enabledAt, array $backupCodeHashes): void
    {
        $this->twoFactorEnabledAt = $enabledAt;
        $this->backupCodes = $backupCodeHashes;
        $this->touch();
    }

    public function resetTwoFactor(): void
    {
        $this->encryptedTotpSecret = null;
        $this->totpSecret = null;
        $this->twoFactorEnabledAt = null;
        $this->backupCodes = null;
        $this->touch();
    }

    /**
     * @return list<string>
     */
    public function getBackupCodeHashes(): array
    {
        return $this->backupCodes ?? [];
    }

    public function hasBackupCodes(): bool
    {
        return [] !== $this->getBackupCodeHashes();
    }

    public function isBackupCode(#[\SensitiveParameter] string $code): bool
    {
        $normalized = self::normalizeBackupCode($code);

        if ('' === $normalized) {
            return false;
        }

        foreach ($this->getBackupCodeHashes() as $hash) {
            if (password_verify($normalized, $hash)) {
                return true;
            }
        }

        return false;
    }

    public function invalidateBackupCode(#[\SensitiveParameter] string $code): void
    {
        $normalized = self::normalizeBackupCode($code);

        if ('' === $normalized) {
            return;
        }

        $remaining = [];

        foreach ($this->getBackupCodeHashes() as $hash) {
            if (password_verify($normalized, $hash)) {
                continue;
            }

            $remaining[] = $hash;
        }

        $this->backupCodes = $remaining;
        $this->touch();
    }

    public static function normalizeBackupCode(#[\SensitiveParameter] string $code): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper($code)) ?? '';
    }

    public function setActive(bool $active): void
    {
        $this->active = $active;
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

    public function __toString(): string
    {
        return $this->email;
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id->toRfc4122(),
            'email' => $this->email,
            'roles' => implode(', ', $this->roles),
            'active' => $this->active ? 'true' : 'false',
            'twoFactorEnabled' => $this->isTwoFactorEnabled() ? 'true' : 'false',
        ];
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
