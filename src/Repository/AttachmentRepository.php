<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Account;
use App\Entity\Attachment;
use App\Entity\Message;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Attachment>
 */
final class AttachmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Attachment::class);
    }

    /**
     * @return list<Attachment>
     */
    public function findByMessage(Message $message): array
    {
        return $this->findBy(['message' => $message], ['id' => 'ASC']);
    }

    /**
     * @return list<string>
     */
    public function findStoragePathsByAccount(Account $account): array
    {
        $result = $this->createQueryBuilder('a')
            ->select('a.storagePath')
            ->join('a.message', 'm')
            ->where('m.account = :account')
            ->andWhere('a.storagePath IS NOT NULL')
            ->setParameter('account', $account)
            ->getQuery()
            ->getSingleColumnResult();

        $paths = [];

        foreach ($result as $value) {
            if (\is_string($value) && '' !== $value) {
                $paths[] = $value;
            }
        }

        return $paths;
    }
}
