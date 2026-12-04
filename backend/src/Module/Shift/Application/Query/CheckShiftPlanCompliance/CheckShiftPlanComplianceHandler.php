<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Query\CheckShiftPlanCompliance;

use App\Module\Shift\Application\ShiftDateRange;
use App\Module\Shift\Domain\Compliance\MinijobLimit;
use App\Module\Shift\Domain\Compliance\PlannedShift;
use App\Module\Shift\Domain\Compliance\ShiftPlanComplianceChecker;
use App\Module\Shift\Domain\Compliance\ShiftPlanViolation;
use App\Module\Shift\Domain\Entity\ShiftWage;
use App\Module\Shift\Domain\Repository\ShiftEntryRepositoryInterface;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Hinweise zum angezeigten Planzeitraum: Arbeitszeitgesetz pro Schicht und
 * Minijob-Grenze pro Monat. Rein lesend — wird nach jeder Planänderung neu
 * abgefragt, die Regeln stehen damit an EINER Stelle (Domain) statt doppelt
 * im Browser.
 *
 * Geladen wird mehr als angezeigt: der Vortag/Folgetag (Ruhezeit über den
 * Wochenrand) und die vollen Kalendermonate (Minijob-Summe), auch wenn die
 * Woche nur einen Teil davon zeigt.
 */
final class CheckShiftPlanComplianceHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ShiftEntryRepositoryInterface $shifts,
        private readonly ShiftPlanComplianceChecker $checker,
    ) {}

    /**
     * @return array{
     *     violations: list<array{employee_id: string, date: string, code: string, minutes: int}>,
     *     minijob: list<array{employee_id: string, month: string, planned_cents: int, limit_cents: int, rate_cents: int, rate_is_minimum_wage: bool, exceeded: bool}>
     * }
     *
     * @throws \DomainException bei ungültigem Zeitraum
     */
    public function __invoke(CheckShiftPlanComplianceQuery $query): array
    {
        $range    = ShiftDateRange::fromStrings($query->from, $query->to);
        $tenantId = Uuid::fromString($query->tenantId);

        $loadFrom = min($range->from->modify('-1 day'), $range->from->modify('first day of this month'));
        $loadTo   = max($range->to->modify('+1 day'), $range->to->modify('last day of this month'));

        $planned = [];
        foreach ($this->shifts->findByTenantAndDateRange($tenantId, $loadFrom, $loadTo) as $entry) {
            $shift = PlannedShift::fromEntry($entry);
            if ($shift !== null) {
                $planned[] = $shift;
            }
        }

        $violations = array_values(array_filter(
            $this->checker->check($planned),
            static fn (ShiftPlanViolation $v) => $range->contains($v->date),
        ));

        return [
            'violations' => array_map(static fn (ShiftPlanViolation $v) => $v->toArray(), $violations),
            'minijob'    => $this->minijobForecast($tenantId, $planned, $range),
        ];
    }

    /**
     * Geplanter Verdienst je Minijobber und Kalendermonat des Zeitraums.
     * Gerechnet mit der Arbeitszeit ohne Pflichtpause (bezahlt wird gearbeitete
     * Zeit) und dem hinterlegten Stundenlohn — fehlt er, mit dem Mindestlohn:
     * der ist die Untergrenze, ein Überschreiten damit also sicher.
     *
     * @param list<PlannedShift> $planned
     *
     * @return list<array{employee_id: string, month: string, planned_cents: int, limit_cents: int, rate_cents: int, rate_is_minimum_wage: bool, exceeded: bool}>
     */
    private function minijobForecast(Uuid $tenantId, array $planned, ShiftDateRange $range): array
    {
        $wages = $this->em->getRepository(ShiftWage::class)->findBy([
            'tenant'  => $this->em->getReference(Tenant::class, $tenantId),
            'minijob' => true,
        ]);
        if ($wages === []) {
            return [];
        }

        $minutes = []; // employeeId → month → Netto-Minuten
        foreach ($planned as $shift) {
            $month = $shift->date->format('Y-m');
            $minutes[$shift->employeeId][$month] = ($minutes[$shift->employeeId][$month] ?? 0) + $shift->netMinutes();
        }

        $result = [];
        foreach ($wages as $wage) {
            foreach ($range->months() as $month) {
                $year         = (int) substr($month, 0, 4);
                $ownRateCents = (int) round($wage->getHourlyRate() * 100);
                $rateCents    = $ownRateCents > 0 ? $ownRateCents : MinijobLimit::minimumWageCents($year);
                $plannedCents = (int) round(($minutes[$wage->getEmployeeId()][$month] ?? 0) * $rateCents / 60);
                $limit        = MinijobLimit::monthlyLimitCents($year);

                $result[] = [
                    'employee_id'          => $wage->getEmployeeId(),
                    'month'                => $month,
                    'planned_cents'        => $plannedCents,
                    'limit_cents'          => $limit,
                    'rate_cents'           => $rateCents,
                    'rate_is_minimum_wage' => $ownRateCents <= 0,
                    'exceeded'             => $plannedCents > $limit,
                ];
            }
        }

        return $result;
    }
}
