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
            ->andWhere('e.deletedAt IS NULL')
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

    public function findOpenClockedInBefore(\DateTimeImmutable $clockedInBefore): array
    {
        /** @var list<TimeClockEntry> */
        return $this->em->createQueryBuilder()
            ->select('e')->from(TimeClockEntry::class, 'e')
            ->where('e.clockOutAt IS NULL')
            ->andWhere('e.clockInAt < :before')
            ->setParameter('before', $clockedInBefore, Types::DATETIME_IMMUTABLE)
            ->orderBy('e.clockInAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findOverlapping(Uuid $tenantId, string $employeeId, \DateTimeImmutable $from, \DateTimeImmutable $to, Uuid $excludeId): array
    {
        /** @var list<TimeClockEntry> */
        return $this->em->createQueryBuilder()
            ->select('e')->from(TimeClockEntry::class, 'e')
            ->where('e.tenant = :tenant')
            ->andWhere('e.deletedAt IS NULL')
            ->andWhere('e.employeeId = :employeeId')
            ->andWhere('e.id <> :exclude')
            ->andWhere('e.clockInAt < :to')
            ->andWhere('e.clockOutAt IS NULL OR e.clockOutAt > :from')
            ->setParameter('tenant', $tenantId, UuidType::NAME)
            ->setParameter('employeeId', $employeeId)
            ->setParameter('exclude', $excludeId, UuidType::NAME)
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)
            ->setParameter('to', $to, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getResult();
    }

    public function findNeedingReview(Uuid $tenantId): array
    {
        /** @var list<TimeClockEntry> */
        return $this->em->createQueryBuilder()
            ->select('e')->from(TimeClockEntry::class, 'e')
            ->where('e.tenant = :tenant')
            ->andWhere('e.deletedAt IS NULL')
            ->andWhere('e.reviewStatus = :pending')
            ->setParameter('tenant', $tenantId, UuidType::NAME)
            ->setParameter('pending', TimeClockEntry::REVIEW_PENDING)
            ->orderBy('e.clockInAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findLatestAwaitingSelfReport(Uuid $tenantId, string $employeeId, \DateTimeImmutable $since): ?TimeClockEntry
    {
        /** @var TimeClockEntry|null */
        return $this->em->createQueryBuilder()
            ->select('e')->from(TimeClockEntry::class, 'e')
            ->where('e.tenant = :tenant')
            ->andWhere('e.deletedAt IS NULL')
            ->andWhere('e.employeeId = :employeeId')
            ->andWhere('e.reviewStatus = :pending')
            ->andWhere('e.autoClosedAt IS NOT NULL')
            ->andWhere('e.selfReportedClockOutAt IS NULL')
            ->andWhere('e.clockInAt >= :since')
            ->setParameter('tenant', $tenantId, UuidType::NAME)
            ->setParameter('employeeId', $employeeId)
            ->setParameter('pending', TimeClockEntry::REVIEW_PENDING)
            ->setParameter('since', $since, Types::DATETIME_IMMUTABLE)
            ->orderBy('e.clockInAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findOneForTenant(Uuid $tenantId, Uuid $entryId): ?TimeClockEntry
    {
        /** @var TimeClockEntry|null */
        return $this->em->createQueryBuilder()
            ->select('e')->from(TimeClockEntry::class, 'e')
            ->where('e.tenant = :tenant')
            ->andWhere('e.deletedAt IS NULL')
            ->andWhere('e.id = :id')
            ->setParameter('tenant', $tenantId, UuidType::NAME)
            ->setParameter('id', $entryId, UuidType::NAME)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findDeletedByTenantAndClockInRange(Uuid $tenantId, \DateTimeImmutable $from, \DateTimeImmutable $toExclusive): array
    {
        /** @var list<TimeClockEntry> */
        return $this->em->createQueryBuilder()
            ->select('e')->from(TimeClockEntry::class, 'e')
            ->where('e.tenant = :tenant')
            ->andWhere('e.deletedAt IS NOT NULL')
            ->andWhere('e.clockInAt >= :from')
            ->andWhere('e.clockInAt < :to')
            ->setParameter('tenant', $tenantId, UuidType::NAME)
            ->setParameter('from', $from, Types::DATETIME_IMMUTABLE)
            ->setParameter('to', $toExclusive, Types::DATETIME_IMMUTABLE)
            ->orderBy('e.clockInAt', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
