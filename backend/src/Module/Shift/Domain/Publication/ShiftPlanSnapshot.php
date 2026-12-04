<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Publication;

use App\Module\Shift\Domain\Entity\ShiftEntry;

/**
 * Stand einer Planwoche zum Zeitpunkt der Veröffentlichung — pro Mitarbeiter
 * die sortierte Liste seiner Einträge als Vergleichsschlüssel.
 *
 * Damit lässt sich ohne Änderungsprotokoll feststellen, WER seit der letzten
 * Veröffentlichung betroffen ist: nur diese Mitarbeiter bekommen beim erneuten
 * Veröffentlichen eine Mail. Ändert jemand eine Schicht hin und wieder zurück,
 * ist der Stand gleich — und niemand wird unnötig benachrichtigt.
 */
final class ShiftPlanSnapshot
{
    /** @param array<string, list<string>> $entries employeeId → sortierte Schlüssel */
    private function __construct(private readonly array $entries) {}

    /** @param iterable<ShiftEntry> $shifts */
    public static function fromShifts(iterable $shifts): self
    {
        $entries = [];
        foreach ($shifts as $s) {
            $entries[$s->getEmployeeId()][] = implode('|', [
                $s->getDate()->format('Y-m-d'),
                $s->getType(),
                $s->getStartTime() ?? '',
                $s->getEndTime() ?? '',
                $s->getNote() ?? '',
            ]);
        }

        return self::normalized($entries);
    }

    /** @param array<mixed> $data aus toArray() (JSON-Spalte) */
    public static function fromArray(array $data): self
    {
        $entries = [];
        foreach ($data as $employeeId => $keys) {
            if (is_string($employeeId) && is_array($keys)) {
                $entries[$employeeId] = array_values(array_map('strval', $keys));
            }
        }

        return self::normalized($entries);
    }

    /** @return array<string, list<string>> */
    public function toArray(): array
    {
        return $this->entries;
    }

    /** @return list<string> Mitarbeiter mit mindestens einem Eintrag */
    public function employeeIds(): array
    {
        return array_keys($this->entries);
    }

    /**
     * Mitarbeiter, deren Einträge sich zwischen den Ständen unterscheiden —
     * auch wer komplett aus der Woche entfernt wurde oder neu hinzukam.
     *
     * @return list<string>
     */
    public function changedEmployeeIds(self $other): array
    {
        $changed = [];
        foreach (array_unique([...array_keys($this->entries), ...array_keys($other->entries)]) as $employeeId) {
            if (($this->entries[$employeeId] ?? []) !== ($other->entries[$employeeId] ?? [])) {
                $changed[] = (string) $employeeId;
            }
        }
        sort($changed);

        return $changed;
    }

    /** @param array<string, list<string>> $entries */
    private static function normalized(array $entries): self
    {
        foreach ($entries as $employeeId => $keys) {
            sort($keys);
            $entries[$employeeId] = $keys;
        }
        ksort($entries);

        return new self($entries);
    }
}
