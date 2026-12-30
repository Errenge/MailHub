<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Account;
use App\Entity\Folder;
use App\Enum\SpecialFolderRole;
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

    /**
     * @return list<Folder>
     */
    public function findAllActiveOrderedByAccountAndName(): array
    {
        /** @var list<Folder> $result */
        $result = $this->createQueryBuilder('f')
            ->select('f', 'a')
            ->join('f.account', 'a')
            ->where('f.active = true')
            ->orderBy('a.name', 'ASC')
            ->addOrderBy('f.name', 'ASC')
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * @return array<string, list<Folder>> keyed by account UUID
     */
    public function findActiveGroupedByAccount(): array
    {
        $grouped = [];

        foreach ($this->findAllActiveOrderedByAccountAndName() as $folder) {
            $grouped[$folder->getAccount()->getId()->toRfc4122()][] = $folder;
        }

        return $grouped;
    }

    public function findOneByAccountAndName(Account $account, string $name): ?Folder
    {
        return $this->findOneBy(['account' => $account, 'name' => $name]);
    }

    public function findOneByAccountAndRole(Account $account, SpecialFolderRole $role): ?Folder
    {
        /** @var Folder|null $folder */
        $folder = $this->createQueryBuilder('f')
            ->where('f.account = :account')
            ->andWhere('f.role = :role')
            ->andWhere('f.active = true')
            ->setParameter('account', $account)
            ->setParameter('role', $role)
            ->orderBy('f.id', 'ASC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $folder;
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
