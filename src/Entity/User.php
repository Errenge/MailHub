<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'app_user')]
#[ORM\UniqueConstraint(name: 'uniq_app_user_email', columns: ['email'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface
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
        ];
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
