<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\MessageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: MessageRepository::class)]
#[ORM\Table(name: 'message')]
#[ORM\UniqueConstraint(name: 'uniq_message_folder_uid', columns: ['folder_id', 'uid'])]
#[ORM\Index(name: 'idx_message_account_date', columns: ['account_id', 'date'])]
#[ORM\Index(name: 'idx_message_folder_read', columns: ['folder_id', 'is_read'])]
#[ORM\Index(name: 'idx_message_folder_date', columns: ['folder_id', 'date'])]
class Message
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Account::class)]
    #[ORM\JoinColumn(name: 'account_id', nullable: false, onDelete: 'CASCADE')]
    private Account $account;

    #[ORM\ManyToOne(targetEntity: Folder::class)]
    #[ORM\JoinColumn(name: 'folder_id', nullable: false, onDelete: 'CASCADE')]
    private Folder $folder;

    #[ORM\Column(type: Types::BIGINT)]
    private int $uid;

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $messageId;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $subject;

    /**
     * @var list<array{name: string, email: string}>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $fromAddresses = [];

    /**
     * @var list<array{name: string, email: string}>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $toAddresses = [];

    /**
     * @var list<array{name: string, email: string}>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $ccAddresses = [];

    /**
     * @var list<array{name: string, email: string}>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $replyToAddresses = [];

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $inReplyTo = null;

    /**
     * @var list<string>
     */
    #[ORM\Column(name: 'reference_ids', type: Types::JSON)]
    private array $referenceIds = [];

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $date = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $snippet = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $bodyText = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $bodyHtml = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $bodyFetchedAt = null;

    #[ORM\Column]
    private bool $isRead = false;

    #[ORM\Column]
    private bool $isFlagged = false;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $size = null;

    #[ORM\Column]
    private bool $hasAttachments = false;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /**
     * @param list<array{name: string, email: string}> $fromAddresses
     * @param list<array{name: string, email: string}> $toAddresses
     * @param list<array{name: string, email: string}> $ccAddresses
     * @param list<array{name: string, email: string}> $replyToAddresses
     * @param list<string>                             $references
     */
    public function __construct(
        Account $account,
        Folder $folder,
        int $uid,
        ?string $messageId = null,
        ?string $subject = null,
        array $fromAddresses = [],
        array $toAddresses = [],
        array $ccAddresses = [],
        array $replyToAddresses = [],
        ?string $inReplyTo = null,
        array $references = [],
        ?\DateTimeImmutable $date = null,
        ?int $size = null,
        bool $hasAttachments = false,
        bool $isRead = false,
        bool $isFlagged = false,
        ?\DateTimeImmutable $createdAt = null,
    ) {
        if ($uid < 1) {
            throw new \InvalidArgumentException('Message UID must be positive.');
        }

        $this->id = Uuid::v7();
        $this->account = $account;
        $this->folder = $folder;
        $this->uid = $uid;
        $this->messageId = $messageId;
        $this->subject = $subject;
        $this->fromAddresses = $fromAddresses;
        $this->toAddresses = $toAddresses;
        $this->ccAddresses = $ccAddresses;
        $this->replyToAddresses = $replyToAddresses;
        $this->inReplyTo = $inReplyTo;
        $this->referenceIds = $references;
        $this->date = $date;
        $this->size = $size;
        $this->hasAttachments = $hasAttachments;
        $this->isRead = $isRead;
        $this->isFlagged = $isFlagged;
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

    public function getFolder(): Folder
    {
        return $this->folder;
    }

    public function getUid(): int
    {
        return $this->uid;
    }

    public function getMessageId(): ?string
    {
        return $this->messageId;
    }

    public function getSubject(): ?string
    {
        return $this->subject;
    }

    /**
     * @return list<array{name: string, email: string}>
     */
    public function getFromAddresses(): array
    {
        return $this->fromAddresses;
    }

    /**
     * @return list<array{name: string, email: string}>
     */
    public function getToAddresses(): array
    {
        return $this->toAddresses;
    }

    /**
     * @return list<array{name: string, email: string}>
     */
    public function getCcAddresses(): array
    {
        return $this->ccAddresses;
    }

    /**
     * @return list<array{name: string, email: string}>
     */
    public function getReplyToAddresses(): array
    {
        return $this->replyToAddresses;
    }

    public function getInReplyTo(): ?string
    {
        return $this->inReplyTo;
    }

    /**
     * @return list<string>
     */
    public function getReferences(): array
    {
        return $this->referenceIds;
    }

    public function getDate(): ?\DateTimeImmutable
    {
        return $this->date;
    }

    public function getSnippet(): ?string
    {
        return $this->snippet;
    }

    public function setSnippet(?string $snippet): void
    {
        $this->snippet = $snippet;
        $this->touch();
    }

    public function getBodyText(): ?string
    {
        return $this->bodyText;
    }

    public function getBodyHtml(): ?string
    {
        return $this->bodyHtml;
    }

    public function getBodyFetchedAt(): ?\DateTimeImmutable
    {
        return $this->bodyFetchedAt;
    }

    public function setBodyContent(?string $bodyText, ?string $bodyHtml, ?\DateTimeImmutable $fetchedAt = null): void
    {
        $this->bodyText = $bodyText;
        $this->bodyHtml = $bodyHtml;
        $this->bodyFetchedAt = $fetchedAt ?? new \DateTimeImmutable();
        $this->touch();
    }

    public function clearBodyContent(): void
    {
        $this->bodyText = null;
        $this->bodyHtml = null;
        $this->bodyFetchedAt = null;
        $this->touch();
    }

    public function isRead(): bool
    {
        return $this->isRead;
    }

    public function isFlagged(): bool
    {
        return $this->isFlagged;
    }

    public function setFlags(bool $isRead, bool $isFlagged): void
    {
        if ($this->isRead !== $isRead || $this->isFlagged !== $isFlagged) {
            $this->isRead = $isRead;
            $this->isFlagged = $isFlagged;
            $this->touch();
        }
    }

    public function moveTo(Folder $folder, int $uid): void
    {
        if ($uid < 1) {
            throw new \InvalidArgumentException('Message UID must be positive.');
        }

        if (!$folder->getAccount()->getId()->equals($this->account->getId())) {
            throw new \InvalidArgumentException('Message can only be moved to a folder of the same account.');
        }

        $this->folder = $folder;
        $this->uid = $uid;
        $this->touch();
    }

    public function getSize(): ?int
    {
        return $this->size;
    }

    public function hasAttachments(): bool
    {
        return $this->hasAttachments;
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
