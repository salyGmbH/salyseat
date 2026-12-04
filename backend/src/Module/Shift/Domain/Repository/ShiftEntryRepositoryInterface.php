<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Repository;

use App\Module\Shift\Domain\Entity\ShiftEntry;
use Symfony\Component\Uid\Uuid;

interface ShiftEntryRepositoryInterface
{
    /**
     * Alle Schichtplan-Einträge eines Tenants mit Datum in [$from, $to] (beide
     * inklusive), sortiert nach Datum.
     *
     * @return list<ShiftEntry>
     */
    public function findByTenantAndDateRange(Uuid $tenantId, \DateTimeImmutable $from, \DateTimeImmutable $to): array;
}
