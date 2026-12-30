<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Account;
use App\Entity\Folder;
use App\Entity\Message;
use App\Enum\SpecialFolderRole;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Message>
 */
final class MessageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Message::class);
    }

    public function findOneById(string $id): ?Message
    {
        try {
            $uuid = Uuid::fromString($id);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $this->find($uuid);
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, Message> keyed by UUID
     */
    public function findByIds(array $ids): array
    {
        $uuids = [];

        foreach ($ids as $id) {
            try {
                $uuids[] = Uuid::fromString($id);
            } catch (\InvalidArgumentException) {
                continue;
            }
        }

        if ([] === $uuids) {
            return [];
        }

        /** @var list<Message> $result */
        $result = $this->createQueryBuilder('m')
            ->select('m', 'a', 'f')
            ->join('m.account', 'a')
            ->join('m.folder', 'f')
            ->where('m.id IN (:ids)')
            ->setParameter('ids', $uuids)
            ->getQuery()
            ->getResult();

        $messages = [];

        foreach ($result as $message) {
            $messages[$message->getId()->toRfc4122()] = $message;
        }

        return $messages;
    }

    /**
     * @return list<Message>
     */
    public function findWithBodyFetchedBefore(\DateTimeImmutable $cutoff): array
    {
        /** @var list<Message> $result */
        $result = $this->createQueryBuilder('m')
            ->where('m.bodyFetchedAt IS NOT NULL')
            ->andWhere('m.bodyFetchedAt < :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->orderBy('m.bodyFetchedAt', 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * @return list<Message>
     */
    public function findWithCachedBodyOrderedByOldestFetch(): array
    {
        /** @var list<Message> $result */
        $result = $this->createQueryBuilder('m')
            ->where('m.bodyFetchedAt IS NOT NULL')
            ->orderBy('m.bodyFetchedAt', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    public function findOneByFolderAndUid(Folder $folder, int $uid): ?Message
    {
        return $this->findOneBy(['folder' => $folder, 'uid' => $uid]);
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
     * @return list<Message>
     */
    public function findPage(MessageListFilter $filter, int $limit, int $offset): array
    {
        /** @var list<Message> $result */
        $result = $this->createFilteredQueryBuilder($filter)
            ->select('m', 'a', 'f')
            ->orderBy('CASE WHEN m.date IS NULL THEN 1 ELSE 0 END', 'ASC')
            ->addOrderBy('m.date', 'DESC')
            ->addOrderBy('m.createdAt', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setFirstResult(max(0, $offset))
            ->setMaxResults(max(1, $limit))
            ->getQuery()
            ->getResult();

        return $result;
    }

    public function countMatching(MessageListFilter $filter): int
    {
        $count = $this->createFilteredQueryBuilder($filter)
            ->select('COUNT(m.id)')
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count;
    }

    public function countUnreadInInbox(?Account $account = null): int
    {
        return $this->countMatching(new MessageListFilter(
            account: $account,
            inboxOnly: true,
            unreadOnly: true,
        ));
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

    private function createFilteredQueryBuilder(MessageListFilter $filter): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('m')
            ->join('m.account', 'a')
            ->join('m.folder', 'f');

        if ($filter->inboxOnly) {
            $queryBuilder
                ->andWhere('f.role = :inboxRole')
                ->andWhere('f.active = true')
                ->setParameter('inboxRole', SpecialFolderRole::Inbox->value);
        }

        if (null !== $filter->account) {
            $queryBuilder
                ->andWhere('m.account = :account')
                ->setParameter('account', $filter->account);
        }

        if (null !== $filter->folder) {
            $queryBuilder
                ->andWhere('m.folder = :folder')
                ->setParameter('folder', $filter->folder);
        }

        if ($filter->unreadOnly) {
            $queryBuilder->andWhere('m.isRead = false');
        }

        if ($filter->flaggedOnly) {
            $queryBuilder->andWhere('m.isFlagged = true');
        }

        return $queryBuilder;
    }
}
