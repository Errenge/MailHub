<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Folder;
use App\Entity\Message;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Message>
 */
final class MessageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Message::class);
    }

    /**
     * @return array<int, Message> keyed by IMAP UID
     */
    public function findByFolderIndexedByUid(Folder $folder): array
    {
        $messages = $this->findBy(['folder' => $folder], ['uid' => 'ASC']);
        $result = [];

        foreach ($messages as $message) {
            $result[$message->getUid()] = $message;
        }

        return $result;
    }

    /**
     * @return list<Message>
     */
    public function findByFolder(Folder $folder): array
    {
        return $this->findBy(['folder' => $folder], ['uid' => 'ASC']);
    }
}
