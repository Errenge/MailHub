<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Account;
use App\Entity\Folder;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Folder>
 */
final class FolderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Folder::class);
    }

    /**
     * @return list<Folder>
     */
    public function findByAccount(Account $account): array
    {
        return $this->findBy(['account' => $account], ['name' => 'ASC']);
    }

    public function findOneByAccountAndName(Account $account, string $name): ?Folder
    {
        return $this->findOneBy(['account' => $account, 'name' => $name]);
    }

    public function findOneById(string $id): ?Folder
    {
        try {
            $uuid = Uuid::fromString($id);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $this->find($uuid);
    }
}
