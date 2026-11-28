<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain;

/**
 * Prüft eine erfasste Arbeitszeit gegen die Kernvorgaben des Arbeitszeitgesetzes
 * (ArbZG): Höchstarbeitszeit (§3), Ruhepausen (§4) und Ruhezeit zwischen zwei
 * Einsätzen (§5). Liefert nur WARNUNGEN, blockiert nie Check-in/Check-out —
 * die Einhaltung des ArbZG ist Pflicht des Arbeitgebers (Tenant), nicht der
 * Software; wir zeigen ihm nur auf, wo eine erfasste Schicht auffällig ist.
 *
 * WICHTIG: Wir erfassen keine separaten Pausenzeiten (kein eigenes "Pause
 * Start/Ende"), sondern nur Check-in/Check-out. Die Pausen-Warnungen sind
 * daher eine Näherung auf Basis der reinen Schichtdauer — hat ein Mitarbeiter
 * real eine Pause gemacht, ohne dafür aus-/einzuchecken, entsteht ein False
 * Positive. Sonn-/Feiertagsregeln sind bewusst NICHT abgebildet: die
 * Ausnahmen für die Gastronomie sind zu branchen-/länderspezifisch, um sie
 * hier pauschal zu prüfen.
 */
final class WorkingTimeComplianceChecker
{
    /** §3 ArbZG: absolute Obergrenze, auch mit Ausgleich nicht überschreitbar. */
    private const MAX_HOURS_MINUTES = 10 * 60;

    /** §4 ArbZG: Ruhepausen-Schwellen. */
    private const BREAK_REQUIRED_AT_MINUTES      = 6 * 60;
    private const LONGER_BREAK_REQUIRED_AT_MINUTES = 9 * 60;

    /** §5 ArbZG: Mindestruhezeit zwischen zwei Arbeitseinsätzen. */
    private const MIN_REST_MINUTES = 11 * 60;

    /**
     * @return list<'max_hours'|'missing_break_30'|'missing_break_45'|'rest_period'>
     */
    public function check(
        int $durationMinutes,
        \DateTimeImmutable $clockInAt,
        ?\DateTimeImmutable $previousClockOutAt,
    ): array {
        $violations = [];

        if ($durationMinutes > self::MAX_HOURS_MINUTES) {
            $violations[] = 'max_hours';
        }

        if ($durationMinutes > self::LONGER_BREAK_REQUIRED_AT_MINUTES) {
            $violations[] = 'missing_break_45';
        } elseif ($durationMinutes > self::BREAK_REQUIRED_AT_MINUTES) {
            $violations[] = 'missing_break_30';
        }

        if ($previousClockOutAt !== null) {
            $restMinutes = (int) round(($clockInAt->getTimestamp() - $previousClockOutAt->getTimestamp()) / 60);
            if ($restMinutes >= 0 && $restMinutes < self::MIN_REST_MINUTES) {
                $violations[] = 'rest_period';
            }
        }

        return $violations;
    }
}