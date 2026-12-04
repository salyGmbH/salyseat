<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Query\ComparePlanWithTimeClock;

final readonly class ComparePlanWithTimeClockQuery
{
    public function __construct(
        public string $tenantId,
        /** "YYYY-MM-DD" */
        public string $from,
        /** "YYYY-MM-DD" (inklusive) */
        public string $to,
        /** gesetzt = nur dieser Mitarbeiter (Betrachter darf nicht alle Zeiterfassungs-Werte sehen) */
        public ?string $onlyEmployeeId = null,
    ) {}
}
