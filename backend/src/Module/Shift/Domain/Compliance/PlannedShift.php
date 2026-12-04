<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Compliance;

use App\Module\Shift\Domain\Entity\ShiftEntry;

/**
 * Eine GEPLANTE Arbeitsschicht als echter Zeitraum [start, end) — Grundlage für
 * die Plan-Prüfungen (Arbeitszeitgesetz, Minijob-Grenze, Soll/Ist-Vergleich).
 *
 * Im Schichtplan stehen Datum + "HH:MM"-Texte; über Mitternacht laufende
 * Schichten (z. B. Nacht 23:00–07:00) enden erst am Folgetag. Gerechnet wird in
 * der Server-Zeitzone (Kernel::boot, Europe/Berlin) über echte Zeitstempel —
 * dadurch stimmen Dauern auch in den Nächten der Zeitumstellung.
 */
final class PlannedShift
{
    /** Abwesenheiten sind Teil des Plans, aber keine Arbeitszeit (Frontend: isAbsence()). */
    public const ABSENCE_TYPES = ['off', 'vacation', 'sick'];

    private function __construct(
        public readonly string $employeeId,
        public readonly \DateTimeImmutable $date,
        public readonly \DateTimeImmutable $start,
        public readonly \DateTimeImmutable $end,
    ) {}

    /**
     * null für Abwesenheiten und Einträge ohne (gültige) Uhrzeiten — die zählen
     * weder als Arbeitszeit noch für Ruhezeiten.
     */
    public static function fromEntry(ShiftEntry $entry): ?self
    {
        if (in_array($entry->getType(), self::ABSENCE_TYPES, true)) {
            return null;
        }

        return self::fromValues($entry->getEmployeeId(), $entry->getDate(), $entry->getStartTime(), $entry->getEndTime());
    }

    public static function fromValues(string $employeeId, \DateTimeImmutable $date, ?string $startTime, ?string $endTime): ?self
    {
        $startMinutes = self::parseTime($startTime);
        $endMinutes   = self::parseTime($endTime);
        if ($startMinutes === null || $endMinutes === null) {
            return null;
        }

        $day   = $date->setTime(0, 0);
        $start = $day->setTime(intdiv($startMinutes, 60), $startMinutes % 60);
        $end   = $day->setTime(intdiv($endMinutes, 60), $endMinutes % 60);
        // Ende <= Start → Schicht läuft über Mitternacht (gleiche Regel wie im Frontend shiftHours()).
        if ($end <= $start) {
            $end = $end->modify('+1 day');
        }

        return new self($employeeId, $day, $start, $end);
    }

    /** Geplante Dauer inkl. Pausen — so, wie die Schicht im Plan steht. */
    public function grossMinutes(): int
    {
        return intdiv($this->end->getTimestamp() - $this->start->getTimestamp(), 60);
    }

    /**
     * Arbeitszeit OHNE die gesetzliche Mindestpause (§4 ArbZG): mehr als 6 Std.
     * → 30 Min., mehr als 9 Std. → 45 Min. Der Plan enthält keine Pausen; wir
     * unterstellen, dass die Pflichtpause innerhalb der Schicht genommen wird.
     * Damit warnt "mehr als 10 Std." erst ab einer Schicht über 10:45 Std. —
     * eine 07:00–17:30-Schicht ist mit 45 Min. Pause noch zulässig.
     */
    public function netMinutes(): int
    {
        $gross = $this->grossMinutes();
        if ($gross - 30 > 9 * 60) {
            return $gross - 45;
        }
        if ($gross > 6 * 60) {
            return $gross - 30;
        }

        return $gross;
    }

    private static function parseTime(?string $time): ?int
    {
        if ($time === null || !preg_match('/^([01]\d|2[0-3]):([0-5]\d)/', $time, $m)) {
            return null;
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }
}
