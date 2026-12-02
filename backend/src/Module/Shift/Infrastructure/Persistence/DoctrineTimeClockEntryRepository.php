<?php

declare(strict_types=1);

namespace App\Module\Shift\Infrastructure\Persistence;

use App\Module\Shift\Domain\Entity\TimeClockEntry;
use App\Module\Shift\Domain\Repository\TimeClockEntryRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\Types\Types;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

final class DoctrineTimeClockEntryRepository implements TimeClockEntryRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    public function findByTenantAndClockInRange(Uuid $tenantId, \DateTimeImmutable $from, \DateTimeImmutable $toExclusive): array
    {
        /** @var list<TimeClockEntry> */
        return $this->em->createQueryBuilder()
            ->select('e')->from(TimeClockEntry::class, 'e')
            ->where('e.tenant = :tenant')
            ->andWhere('e.clockInAt >= :from')
            ->andWhere('e.clockInAt < :to')
            // UUID mit explizitem Typ binden — sonst vergleicht Doctrine gegen die
            // BINARY(16)-Spalte als Text und findet still nichts.
            ->setParameter('tenant', $tenantId, UuidType::NAME)
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)
            ->setParameter('to', $toExclusive, Types::DATETIME_IMMUTABLE)
            ->orderBy('e.clockInAt', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
