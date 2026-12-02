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
 * Seit Einführung des expliziten Pause-Buttons (TimeClockEntry::startPause/
 * endPause) erfassen wir echte Pausenzeiten innerhalb einer Schicht — §3
 * (Höchstarbeitszeit) und §4 (Ruhepausen) werden daher gegen die NETTO-
 * Arbeitszeit geprüft (Bruttodauer minus tatsächlich erfasste Pause), nicht
 * mehr nur gegen die rohe Check-in-bis-Check-out-Spanne. Für ältere Einträge
 * ohne Pausendaten (oder wenn ein Mitarbeiter statt des Pause-Buttons einfach
 * aus- und wiedereincheckt) ist die erfasste Pausenzeit 0 — dann verhält sich
 * die Prüfung wie vorher (Näherung auf Basis der reinen Schichtdauer).
 * Sonn-/Feiertagsregeln sind bewusst NICHT abgebildet: die Ausnahmen für die
 * Gastronomie sind zu branchen-/länderspezifisch, um sie hier pauschal zu prüfen.
 *
 * Wichtig für §5 (Ruhezeit): "letzter Check-out" ist NICHT automatisch
 * "Feierabend" — ein Mitarbeiter kann auch ohne den Pause-Button aus- und
 * wieder einchecken (z. B. weil er ihn vergessen hat, oder bei einer echten
 * Split-Schicht). Ohne Unterscheidung würde JEDES kurze Wiedereinstempeln
 * fälschlich als §5-Verstoß gemeldet. Deshalb greift die Ruhezeit-Prüfung erst
 * ab einer Mindestlücke (BREAK_GAP_THRESHOLD_MINUTES) — kürzere Lücken gelten
 * als vergessene Pause und werden nicht gegen §5 geprüft.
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
     * Default für die Pausen-Schwelle, falls der Aufrufer keine tenant-spezifische
     * Einstellung übergibt (z. B. in Tests). Der eigentliche, produktiv genutzte
     * Wert kommt pro Tenant aus ShiftSettings::getBreakGapThresholdMinutes() —
     * kein Gesetzeswert, sondern eine vom Tenant einstellbare Näherung.
     */
    private const DEFAULT_BREAK_GAP_THRESHOLD_MINUTES = 4 * 60;

    /**
     * @return list<'max_hours'|'missing_break_30'|'missing_break_45'|'rest_period'>
     */
    public function check(
        int $durationMinutes,
        \DateTimeImmutable $clockInAt,
        ?\DateTimeImmutable $previousClockOutAt,
        int $breakGapThresholdMinutes = self::DEFAULT_BREAK_GAP_THRESHOLD_MINUTES,
        int $pauseMinutesTaken = 0,
    ): array {
        $violations = [];

        // Netto = Bruttodauer minus tatsächlich erfasste Pause (s. Klassen-Docblock).
        $netMinutes = max(0, $durationMinutes - $pauseMinutesTaken);

        if ($netMinutes > self::MAX_HOURS_MINUTES) {
            $violations[] = 'max_hours';
        }

        if ($netMinutes > self::LONGER_BREAK_REQUIRED_AT_MINUTES && $pauseMinutesTaken < 45) {
            $violations[] = 'missing_break_45';
        } elseif ($netMinutes > self::BREAK_REQUIRED_AT_MINUTES && $pauseMinutesTaken < 30) {
            $violations[] = 'missing_break_30';
        }

        if ($previousClockOutAt !== null) {
            $restMinutes = (int) round(($clockInAt->getTimestamp() - $previousClockOutAt->getTimestamp()) / 60);
            // Nur Lücken ab der Pausen-Schwelle als potenziellen §5-Verstoß werten —
            // kürzere Lücken sind eine normale Pause innerhalb derselben Schicht (s. Klassen-Docblock).
            if ($restMinutes >= $breakGapThresholdMinutes && $restMinutes < self::MIN_REST_MINUTES) {
                $violations[] = 'rest_period';
            }
        }

        return $violations;
    }
}
