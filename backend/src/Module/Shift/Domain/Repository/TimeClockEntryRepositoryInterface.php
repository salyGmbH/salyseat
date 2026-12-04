<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Repository;

use App\Module\Shift\Domain\Entity\TimeClockEntry;
use Symfony\Component\Uid\Uuid;

interface TimeClockEntryRepositoryInterface
{
    /**
     * Alle Einträge eines Tenants mit Check-in in [$from, $toExclusive) —
     * inklusive noch offener Einträge, sortiert nach Check-in. Gelöschte
     * Fehlstempelungen sind in keiner Abfrage enthalten (außer der eigenen unten).
     *
     * @return list<TimeClockEntry>
     */
    public function findByTenantAndClockInRange(Uuid $tenantId, \DateTimeImmutable $from, \DateTimeImmutable $toExclusive): array;

    /**
     * Noch offene Einträge ALLER Tenants mit Check-in vor $clockedInBefore —
     * Kandidaten für das automatische Beenden (Hintergrund-Job).
     *
     * @return list<TimeClockEntry>
     */
    public function findOpenClockedInBefore(\DateTimeImmutable $clockedInBefore): array;

    /**
     * Andere Einträge desselben Mitarbeiters, die [$from, $to) überschneiden
     * (offene zählen bis jetzt) — eine Korrektur darf keine Doppelzeiten erzeugen.
     *
     * @return list<TimeClockEntry>
     */
    public function findOverlapping(Uuid $tenantId, string $employeeId, \DateTimeImmutable $from, \DateTimeImmutable $to, Uuid $excludeId): array;

    /** @return list<TimeClockEntry> zu prüfende Einträge eines Tenants, älteste zuerst */
    public function findNeedingReview(Uuid $tenantId): array;

    /**
     * Jüngster automatisch beendete, noch zu prüfende Eintrag des Mitarbeiters
     * (Check-in ab $since), zu dem er selbst noch keine Zeit angegeben hat —
     * danach fragt das Kiosk beim Einstempeln ("Später" fragt beim nächsten Mal erneut).
     */
    public function findLatestAwaitingSelfReport(Uuid $tenantId, string $employeeId, \DateTimeImmutable $since): ?TimeClockEntry;

    public function findOneForTenant(Uuid $tenantId, Uuid $entryId): ?TimeClockEntry;

    /** @return list<TimeClockEntry> gelöschte Fehlstempelungen (Nachweis in der Auswertung) */
    public function findDeletedByTenantAndClockInRange(Uuid $tenantId, \DateTimeImmutable $from, \DateTimeImmutable $toExclusive): array;
}
