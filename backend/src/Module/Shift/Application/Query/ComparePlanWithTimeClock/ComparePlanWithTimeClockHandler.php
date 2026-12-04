<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Query\ComparePlanWithTimeClock;

use App\Module\Shift\Application\ShiftDateRange;
use App\Module\Shift\Domain\Compliance\PlannedShift;
use App\Module\Shift\Domain\Repository\ShiftEntryRepositoryInterface;
use App\Module\Shift\Domain\Repository\TimeClockEntryRepositoryInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Soll/Ist pro Mitarbeiter und Tag: geplante Schichtdauer vs. gestempelte Zeit.
 *
 * Beide Seiten BRUTTO (inkl. Pausen) — der Plan enthält keine Pausen, ein
 * Netto-Vergleich würde also Äpfel mit Birnen vergleichen. Die Zeiterfassung
 * zeigt in ihrer Auswertung dieselbe Bruttodauer.
 *
 * Zuordnung zum Tag: Schicht nach Plandatum, Stempelung nach Check-in-Datum —
 * eine Nachtschicht 23–07 Uhr zählt damit auf beiden Seiten zum Starttag.
 * Noch offene Stempelungen zählen bis jetzt (`open` = true), wie in der Zeiterfassung.
 */
final class ComparePlanWithTimeClockHandler
{
    public function __construct(
        private readonly ShiftEntryRepositoryInterface $shifts,
        private readonly TimeClockEntryRepositoryInterface $timeClock,
    ) {}

    /**
     * @return list<array{employee_id: string, date: string, planned_minutes: int, actual_minutes: int, open: bool}>
     *
     * @throws \DomainException bei ungültigem Zeitraum
     */
    public function __invoke(ComparePlanWithTimeClockQuery $query): array
    {
        $range    = ShiftDateRange::fromStrings($query->from, $query->to);
        $tenantId = Uuid::fromString($query->tenantId);
        $only     = $query->onlyEmployeeId;

        $rows = [];
        $row  = static function (string $employeeId, string $date) use (&$rows): void {
            $rows[$employeeId . '|' . $date] ??= [
                'employee_id'     => $employeeId,
                'date'            => $date,
                'planned_minutes' => 0,
                'actual_minutes'  => 0,
                'open'            => false,
            ];
        };

        foreach ($this->shifts->findByTenantAndDateRange($tenantId, $range->from, $range->to) as $entry) {
            if ($only !== null && $entry->getEmployeeId() !== $only) continue;
            $shift = PlannedShift::fromEntry($entry);
            if ($shift === null) continue;

            $key = $entry->getEmployeeId() . '|' . $shift->date->format('Y-m-d');
            $row($entry->getEmployeeId(), $shift->date->format('Y-m-d'));
            $rows[$key]['planned_minutes'] += $shift->grossMinutes();
        }

        // Gerundet wie ShiftPlanController::durationMinutes() — gleiche Zahl wie in der Zeiterfassung.
        $now = new \DateTimeImmutable();
        foreach ($this->timeClock->findByTenantAndClockInRange($tenantId, $range->from, $range->endExclusive()) as $entry) {
            if ($only !== null && $entry->getEmployeeId() !== $only) continue;

            $date = $entry->getClockInAt()->format('Y-m-d');
            $key  = $entry->getEmployeeId() . '|' . $date;
            $row($entry->getEmployeeId(), $date);
            $end = $entry->getClockOutAt() ?? $now;
            $rows[$key]['actual_minutes'] += max(0, (int) round(($end->getTimestamp() - $entry->getClockInAt()->getTimestamp()) / 60));
            $rows[$key]['open'] = $rows[$key]['open'] || $entry->isOpen();
        }

        ksort($rows);

        return array_values($rows);
    }
}
