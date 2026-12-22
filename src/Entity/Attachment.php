<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AttachmentRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: AttachmentRepository::class)]
#[ORM\Table(name: 'attachment')]
#[ORM\Index(name: 'idx_attachment_message', columns: ['message_id'])]
class Attachment
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Message::class)]
    #[ORM\JoinColumn(name: 'message_id', nullable: false, onDelete: 'CASCADE')]
    private Message $message;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $fileName;

    #[ORM\Column(length: 255)]
    private string $mimeType;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $size;

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $contentId;

    #[ORM\Column]
    private bool $inline;

    #[ORM\Column(length: 512, nullable: true)]
    private ?string $storagePath = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        Message $message,
        ?string $fileName,
        string $mimeType,
        ?int $size = null,
        ?string $contentId = null,
        bool $inline = false,
        ?\DateTimeImmutable $createdAt = null,
    ) {
        $this->id = Uuid::v7();
        $this->message = $message;
        $this->fileName = $fileName;
        $this->mimeType = $mimeType;
        $this->size = $size;
        $this->contentId = $contentId;
        $this->inline = $inline;
        $this->createdAt = $createdAt ?? new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getMessage(): Message
    {
        return $this->message;
    }

    public function getFileName(): ?string
    {
        return $this->fileName;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function getSize(): ?int
    {
        return $this->size;
    }

    public function getContentId(): ?string
    {
        return $this->contentId;
    }

    public function isInline(): bool
    {
        return $this->inline;
    }

    public function getStoragePath(): ?string
    {
        return $this->storagePath;
    }

    public function setStoragePath(?string $storagePath): void
    {
        $this->storagePath = $storagePath;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
