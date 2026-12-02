<?php

declare(strict_types=1);

namespace App\Module\Audit\Domain\Repository;

use App\Module\Audit\Domain\Entity\AuditLogEntry;
use App\Module\Tenant\Domain\Entity\Tenant;
use Symfony\Component\Uid\Uuid;

interface AuditLogRepositoryInterface
{
    public function save(AuditLogEntry $entry): void;

    /**
     * Verlauf eines Objekts, neueste zuerst. Tenant ist Pflicht — es gibt kein
     * DB-seitiges Tenant-Scoping, eine fremde entity_id darf nichts liefern.
     * Mit subjectFrom/subjectTo nur Einträge, deren Bezugszeitraum diesen
     * Zeitraum überschneidet (Einträge ohne Bezugszeitraum fallen dann raus).
     *
     * @return AuditLogEntry[]
     */
    public function findForEntity(
        Tenant $tenant,
        string $entityType,
        Uuid $entityId,
        int $limit = 100,
        ?\DateTimeImmutable $subjectFrom = null,
        ?\DateTimeImmutable $subjectTo = null,
    ): array;

    /**
     * Alle Aktionen an Reservierungen, die an einem Tag in einem Venue stattfinden
     * (Bezug = Reservierungstag, nicht Zeitpunkt der Aktion) — für das
     * "Änderungen"-Modal im Raumplan. Neueste zuerst, inkl. Reservierungs-Eckdaten.
     *
     * @return list<array<string, mixed>>
     */
    public function findForReservationsOnDay(Tenant $tenant, Uuid $venueId, \DateTimeImmutable $day, int $limit = 300): array;

    /**
     * Protokoll eines Zeitraums, optional auf einen Mitarbeiter eingeschränkt, neueste zuerst.
     *
     * @return AuditLogEntry[]
     */
    public function findForTenant(
        Tenant $tenant,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        ?int $employeeNumber = null,
        ?string $entityType = null,
        int $limit = 200,
    ): array;
}
