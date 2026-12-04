<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Compliance;

/**
 * Prüft den SCHICHTPLAN (Soll) gegen das Arbeitszeitgesetz — Gegenstück zum
 * WorkingTimeComplianceChecker, der die gestempelten Zeiten (Ist) prüft.
 * Wer Verstöße schon beim Planen sieht, muss sie nicht erst in der
 * Zeiterfassung entdecken.
 *
 * Wie dort nur WARNUNGEN, nie eine Sperre: Ausnahmen (Tarifvertrag,
 * Betriebsvereinbarung, Notfall) kennt nur der Betrieb selbst.
 *
 * Bewusst anders als beim Ist-Checker:
 *  - Ruhezeit (§5): Gaststätten dürfen sie um bis zu 1 Std. auf 10 Std. kürzen,
 *    wenn das innerhalb von 4 Wochen ausgeglichen wird (§5 Abs. 2 ArbZG). 10–11 Std.
 *    ist deshalb nur ein Hinweis (REST_PERIOD_SHORTENED), unter 10 Std. ein Verstoß.
 *  - Keine Pausen-Schwelle: geplante Schichten sind eindeutige Einsätze, eine
 *    "vergessene Pause" wie beim Aus-/Einstempeln gibt es hier nicht.
 *  - Pausen (§4): stehen nicht im Plan, die Pflichtpause wird unterstellt
 *    (PlannedShift::netMinutes()) — daher kein eigener Pausen-Hinweis.
 */
final class ShiftPlanComplianceChecker
{
    private const MAX_NET_MINUTES          = 10 * 60;
    private const MIN_REST_MINUTES         = 11 * 60;
    private const MIN_REST_GASTRO_MINUTES  = 10 * 60;

    /**
     * @param list<PlannedShift> $shifts beliebige Reihenfolge, beliebig viele Mitarbeiter.
     *                                   Für Ruhezeiten am Rand des Zeitraums muss der
     *                                   Aufrufer die Nachbartage mitliefern.
     *
     * @return list<ShiftPlanViolation> Ruhezeit-/Überlappungs-Hinweise hängen an der
     *                                  SPÄTEREN Schicht (dort muss man umplanen).
     */
    public function check(array $shifts): array
    {
        $byEmployee = [];
        foreach ($shifts as $shift) {
            $byEmployee[$shift->employeeId][] = $shift;
        }

        $violations = [];
        foreach ($byEmployee as $employeeId => $list) {
            usort($list, static fn (PlannedShift $a, PlannedShift $b) => $a->start <=> $b->start);

            $previous = null;
            foreach ($list as $shift) {
                $date = $shift->date->format('Y-m-d');
                $net  = $shift->netMinutes();
                if ($net > self::MAX_NET_MINUTES) {
                    $violations[] = new ShiftPlanViolation((string) $employeeId, $date, ShiftPlanViolation::MAX_HOURS, $net);
                }

                if ($previous !== null) {
                    $rest = intdiv($shift->start->getTimestamp() - $previous->end->getTimestamp(), 60);
                    $code = match (true) {
                        $rest < 0                              => ShiftPlanViolation::OVERLAP,
                        $rest < self::MIN_REST_GASTRO_MINUTES  => ShiftPlanViolation::REST_PERIOD,
                        $rest < self::MIN_REST_MINUTES         => ShiftPlanViolation::REST_PERIOD_SHORTENED,
                        default                                => null,
                    };
                    if ($code !== null) {
                        $violations[] = new ShiftPlanViolation((string) $employeeId, $date, $code, abs($rest));
                    }
                }

                // Die Schicht mit dem spätesten Ende ist die Referenz für die nächste —
                // eine kurze Schicht innerhalb einer langen darf das Ende nicht "zurückdrehen".
                if ($previous === null || $shift->end > $previous->end) {
                    $previous = $shift;
                }
            }
        }

        return $violations;
    }
}
