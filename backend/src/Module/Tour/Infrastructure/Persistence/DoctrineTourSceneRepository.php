<?php

declare(strict_types=1);

namespace App\Module\Tour\Infrastructure\Persistence;

use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Tour\Domain\Entity\TourScene;
use App\Module\Tour\Domain\Repository\TourSceneRepositoryInterface;
use App\Module\Venue\Domain\Entity\Venue;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/** @extends ServiceEntityRepository<TourScene> */
class DoctrineTourSceneRepository extends ServiceEntityRepository implements TourSceneRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TourScene::class);
    }

    public function save(TourScene $scene): void
    {
        $this->getEntityManager()->persist($scene);
        $this->getEntityManager()->flush();
    }

    public function delete(TourScene $scene): void
    {
        $this->getEntityManager()->remove($scene);
        $this->getEntityManager()->flush();
    }

    public function findForTenant(Uuid $id, Tenant $tenant): ?TourScene
    {
        return $this->createQueryBuilder('s')
            ->where('s.id = :id')
            ->andWhere('s.tenant = :tenant')
            ->setParameter('id', $id, UuidType::NAME)
            ->setParameter('tenant', $tenant->getId(), UuidType::NAME)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findByVenue(Venue $venue): array
    {
        return $this->createQueryBuilder('s')
            ->where('s.venue = :venue')
            ->setParameter('venue', $venue->getId(), UuidType::NAME)
            ->orderBy('s.position', 'ASC')
            ->addOrderBy('s.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findPublicByTenant(Tenant $tenant): array
    {
        return $this->createQueryBuilder('s')
            ->join('s.venue', 'v')
            ->where('s.tenant = :tenant')
            ->andWhere('v.active = true')
            ->setParameter('tenant', $tenant->getId(), UuidType::NAME)
            ->orderBy('v.name', 'ASC')
            ->addOrderBy('s.position', 'ASC')
            ->addOrderBy('s.createdAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function countByVenue(Venue $venue): int
    {
        return (int) $this->createQueryBuilder('s')
            ->select('COUNT(s.id)')
            ->where('s.venue = :venue')
            ->setParameter('venue', $venue->getId(), UuidType::NAME)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function existsForTenant(Tenant $tenant): bool
    {
        return $this->createQueryBuilder('s')
            ->select('1')
            ->join('s.venue', 'v')
            ->where('s.tenant = :tenant')
            ->andWhere('v.active = true')
            ->setParameter('tenant', $tenant->getId(), UuidType::NAME)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult() !== null;
    }
}
