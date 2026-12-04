<?php

declare(strict_types=1);

namespace App\Module\Pos\Infrastructure\Persistence;

use App\Module\Pos\Domain\Entity\PosSyncState;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<PosSyncState> */
class DoctrinePosSyncStateRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PosSyncState::class);
    }

    public function findForTenant(Tenant $tenant): ?PosSyncState
    {
        return $this->findOneBy(['tenant' => $tenant]);
    }

    public function getOrCreate(Tenant $tenant): PosSyncState
    {
        $state = $this->findForTenant($tenant);
        if ($state === null) {
            $state = new PosSyncState($tenant);
            $this->save($state);
        }

        return $state;
    }

    public function save(PosSyncState $state): void
    {
        $em = $this->getEntityManager();
        $em->persist($state);
        $em->flush();
    }

    /**
     * Lauf für diesen Tenant atomar beanspruchen. Ein einzelnes UPDATE mit
     * Bedingung ist auch über mehrere Prozesse/Container sicher (anders als ein
     * Datei-Lock, LOCK_DSN=flock gilt nur pro Container). false = läuft schon.
     */
    public function claim(PosSyncState $state, \DateTimeImmutable $now): bool
    {
        $affected = $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE pos_sync_states
                SET locked_until = ?
              WHERE id = UNHEX(REPLACE(?, '-', ''))
                AND (locked_until IS NULL OR locked_until < ?)",
            [
                $now->modify('+' . PosSyncState::LOCK_TTL_SECONDS . ' seconds')->format('Y-m-d H:i:s'),
                (string) $state->getId(),
                $now->format('Y-m-d H:i:s'),
            ],
        );

        return $affected === 1;
    }

    public function release(PosSyncState $state): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            "UPDATE pos_sync_states SET locked_until = NULL WHERE id = UNHEX(REPLACE(?, '-', ''))",
            [(string) $state->getId()],
        );
    }
}
