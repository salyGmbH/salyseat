<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Compliance;

/**
 * Ein Hinweis zu einer geplanten Schicht. `minutes` trägt den Messwert, den die
 * Oberfläche anzeigt (Arbeitszeit bei max_hours, Ruhezeit bei rest_*, Überlappung
 * bei overlap) — damit der Hinweis konkret ist ("nur 8 Std. Ruhezeit") statt nur
 * "Verstoß".
 */
final class ShiftPlanViolation
{
    /** Mehr als 10 Std. Arbeitszeit am Tag (§3 ArbZG), Pflichtpause schon abgezogen. */
    public const MAX_HOURS = 'max_hours';
    /** Weniger als 10 Std. Ruhezeit — auch mit der Gastro-Ausnahme unzulässig (§5 ArbZG). */
    public const REST_PERIOD = 'rest_period';
    /** 10–11 Std. Ruhezeit: in der Gastronomie erlaubt, muss aber ausgeglichen werden (§5 Abs. 2). */
    public const REST_PERIOD_SHORTENED = 'rest_period_shortened';
    /** Schicht beginnt, bevor die vorherige (über Mitternacht laufende) endet. */
    public const OVERLAP = 'overlap';

    public function __construct(
        public readonly string $employeeId,
        public readonly string $date,
        public readonly string $code,
        public readonly int $minutes,
    ) {}

    /** @return array{employee_id: string, date: string, code: string, minutes: int} */
    public function toArray(): array
    {
        return [
            'employee_id' => $this->employeeId,
            'date'        => $this->date,
            'code'        => $this->code,
            'minutes'     => $this->minutes,
        ];
    }
}
