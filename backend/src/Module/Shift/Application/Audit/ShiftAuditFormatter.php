<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Audit;

use App\Module\Shift\Domain\Entity\ShiftEntry;

/**
 * Lesbare Beschreibung von Schichten für den Audit-Trail, z. B.
 * "Lena Vogel · Fr 03.10. · Früh 07:00–15:00".
 *
 * Schicht-Typen sind im Frontend definiert (SHIFT_DEFS) bzw. als eigene Schichten
 * in den Schicht-Einstellungen (userShifts: id → name) — hier gespiegelt, damit der
 * Verlauf auch nach Umbenennen/Löschen eines Typs noch lesbar bleibt (Snapshot).
 */
final class ShiftAuditFormatter
{
    private const BUILT_IN = [
        'early'    => 'Früh',
        'late'     => 'Spät',
        'night'    => 'Nacht',
        'custom'   => 'Individuell',
        'off'      => 'Frei',
        'vacation' => 'Urlaub',
        'sick'     => 'Krank',
    ];

    private const WEEKDAYS = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];

    /**
     * @param array<string, string> $staffNames employeeId → Name
     * @param array|null            $userShifts ShiftSettings::getUserShifts()
     */
    public function __construct(
        private readonly array $staffNames,
        private readonly ?array $userShifts,
    ) {}

    public function describe(ShiftEntry $s, ?string $employeeId = null): string
    {
        return $this->describeValues(
            $employeeId ?? $s->getEmployeeId(),
            $s->getDate(),
            $s->getType(),
            $s->getStartTime(),
            $s->getEndTime(),
            $s->getNote(),
        );
    }

    public function describeValues(
        string $employeeId,
        \DateTimeImmutable $date,
        string $type,
        ?string $start,
        ?string $end,
        ?string $note,
    ): string {
        return $this->employee($employeeId) . ' · ' . $this->describeDayValues($date, $type, $start, $end, $note);
    }

    /**
     * Ohne Mitarbeiter, z. B. "Mo 13.10. · Früh 07:00–15:00" — für die Mail an
     * den Mitarbeiter selbst (Veröffentlichung des Plans).
     */
    public function describeDay(ShiftEntry $s): string
    {
        return $this->describeDayValues($s->getDate(), $s->getType(), $s->getStartTime(), $s->getEndTime(), $s->getNote());
    }

    private function describeDayValues(\DateTimeImmutable $date, string $type, ?string $start, ?string $end, ?string $note): string
    {
        $parts = [
            self::WEEKDAYS[(int) $date->format('N') - 1] . ' ' . $date->format('d.m.'),
            trim($this->typeLabel($type) . ($start && $end ? ' ' . substr($start, 0, 5) . '–' . substr($end, 0, 5) : '')),
        ];
        if ($note !== null && $note !== '') {
            $parts[] = '„' . $note . '"';
        }

        return implode(' · ', $parts);
    }

    public function employee(string $employeeId): string
    {
        return $this->staffNames[$employeeId] ?? 'Unbekannter Mitarbeiter';
    }

    private function typeLabel(string $type): string
    {
        if (isset(self::BUILT_IN[$type])) {
            return self::BUILT_IN[$type];
        }
        foreach ($this->userShifts ?? [] as $us) {
            if (is_array($us) && ($us['id'] ?? null) === $type) {
                return (string) ($us['name'] ?? $type);
            }
        }

        return $type;
    }
}
