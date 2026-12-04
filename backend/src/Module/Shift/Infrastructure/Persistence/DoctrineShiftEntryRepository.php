<?php

declare(strict_types=1);

namespace App\Module\Shift\Infrastructure\Persistence;

use App\Module\Shift\Domain\Entity\ShiftEntry;
use App\Module\Shift\Domain\Repository\ShiftEntryRepositoryInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

final class DoctrineShiftEntryRepository implements ShiftEntryRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    public function findByTenantAndDateRange(Uuid $tenantId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        /** @var list<ShiftEntry> */
        return $this->em->createQueryBuilder()
            ->select('s')->from(ShiftEntry::class, 's')
            ->where('s.tenant = :tenant')
            ->andWhere('s.date >= :from')
            ->andWhere('s.date <= :to')
            // UUID mit explizitem Typ binden (BINARY(16)), s. DoctrineTimeClockEntryRepository.
            ->setParameter('tenant', $tenantId, UuidType::NAME)
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->orderBy('s.date', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
