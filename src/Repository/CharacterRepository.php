<?php
declare(strict_types=1);

namespace LotGD2\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use LotGD2\Entity\Mapped\Character;

/**
 * @extends ServiceEntityRepository<Character>
 */
class CharacterRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Character::class);
    }

    /** @return list<array{id:int,name:string,level:int}> */
    public function listDossierRivals(int $viewerAccountId, int $offset, int $limit): array
    {
        return $this->dossierRivals($viewerAccountId)
            ->select('c.id, c.name, c.level')
            ->orderBy('c.id', 'ASC')
            ->setFirstResult($offset)
            ->setMaxResults($limit)
            ->getQuery()->getArrayResult();
    }

    public function findDossierRival(int $viewerAccountId, int $characterId): ?Character
    {
        return $this->dossierRivals($viewerAccountId)
            ->andWhere('c.id = :rival')->setParameter('rival', $characterId)
            ->getQuery()->getOneOrNullResult();
    }

    private function dossierRivals(int $viewerAccountId): QueryBuilder
    {
        return $this->createQueryBuilder('c')
            ->where('c.account IS NOT NULL')
            ->andWhere('IDENTITY(c.account) <> :viewer')
            ->setParameter('viewer', $viewerAccountId);
    }

    public function countOwnedCharacters(): int
    {
        return (int) $this->createQueryBuilder("c")
            ->select("COUNT(c)")
            ->getQuery()
            ->getSingleScalarResult();
    }
}
