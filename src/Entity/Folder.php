<?php

declare(strict_types=1);

namespace App\Entity;

use App\Enum\SpecialFolderRole;
use App\Repository\FolderRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: FolderRepository::class)]
#[ORM\Table(name: 'folder')]
#[ORM\UniqueConstraint(name: 'uniq_folder_account_name', columns: ['account_id', 'name'])]
#[ORM\Index(name: 'idx_folder_role_active', columns: ['role', 'active'])]
class Folder
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Account::class)]
    #[ORM\JoinColumn(name: 'account_id', nullable: false, onDelete: 'CASCADE')]
    private Account $account;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(length: 16)]
    private string $delimiter;

    #[ORM\Column(length: 20, enumType: SpecialFolderRole::class)]
    private SpecialFolderRole $role;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $uidValidity = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $uidNext = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $highestModseq = null;

    #[ORM\Column]
    private bool $active = true;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSyncedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        Account $account,
        string $name,
        string $delimiter,
        SpecialFolderRole $role,
        ?\DateTimeImmutable $createdAt = null,
    ) {
        $this->id = Uuid::v7();
        $this->account = $account;
        $this->setName($name);
        $this->delimiter = $delimiter;
        $this->role = $role;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getAccount(): Account
    {
        return $this->account;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $trimmed = trim($name);

        if ('' === $trimmed || mb_strlen($trimmed) > 255) {
            throw new \InvalidArgumentException('Folder name must be between 1 and 255 characters.');
        }

        $this->name = $trimmed;
        $this->touch();
    }

    public function getDelimiter(): string
    {
        return $this->delimiter;
    }

    public function setDelimiter(string $delimiter): void
    {
        $this->delimiter = mb_substr($delimiter, 0, 16);
        $this->touch();
    }

    public function getRole(): SpecialFolderRole
    {
        return $this->role;
    }

    public function setRole(SpecialFolderRole $role): void
    {
        $this->role = $role;
        $this->touch();
    }

    public function getUidValidity(): ?int
    {
        return $this->uidValidity;
    }

    public function setUidValidity(?int $uidValidity): void
    {
        $this->uidValidity = $uidValidity;
        $this->touch();
    }

    public function getUidNext(): ?int
    {
        return $this->uidNext;
    }

    public function setUidNext(?int $uidNext): void
    {
        $this->uidNext = $uidNext;
        $this->touch();
    }

    public function getHighestModseq(): ?int
    {
        return $this->highestModseq;
    }

    public function setHighestModseq(?int $highestModseq): void
    {
        $this->highestModseq = $highestModseq;
        $this->touch();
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

    public function getLastSyncedAt(): ?\DateTimeImmutable
    {
        return $this->lastSyncedAt;
    }

    public function setLastSyncedAt(?\DateTimeImmutable $lastSyncedAt): void
    {
        $this->lastSyncedAt = $lastSyncedAt;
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

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }
}
