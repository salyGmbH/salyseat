<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Repository;

use App\Module\Shift\Domain\Entity\TimeClockEntry;
use Symfony\Component\Uid\Uuid;

interface TimeClockEntryRepositoryInterface
{
    /**
     * Alle Einträge eines Tenants mit Check-in in [$from, $toExclusive) —
     * inklusive noch offener Einträge, sortiert nach Check-in.
     *
     * @return list<TimeClockEntry>
     */
    public function findByTenantAndClockInRange(Uuid $tenantId, \DateTimeImmutable $from, \DateTimeImmutable $toExclusive): array;
}
