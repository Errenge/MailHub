<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Account;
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

    /**
     * @return array<string, int> unread count keyed by folder UUID
     */
    public function countUnreadByFolderForAccount(Account $account): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->createQueryBuilder('m')
            ->select('f.id AS folderId, COUNT(m.id) AS unreadCount')
            ->join('m.folder', 'f')
            ->where('m.account = :account')
            ->andWhere('m.isRead = false')
            ->setParameter('account', $account)
            ->groupBy('f.id')
            ->getQuery()
            ->getArrayResult();

        $counts = [];

        foreach ($rows as $row) {
            $folderId = $row['folderId'] ?? null;
            $unreadCount = $row['unreadCount'] ?? 0;

            if (!\is_string($folderId) && !$folderId instanceof \Stringable) {
                continue;
            }

            if (!\is_int($unreadCount) && !\is_string($unreadCount)) {
                continue;
            }

            $counts[(string) $folderId] = (int) $unreadCount;
        }

        return $counts;
    }
}
