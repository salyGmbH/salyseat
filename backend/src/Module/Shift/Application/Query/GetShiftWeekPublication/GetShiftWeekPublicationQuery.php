<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Query\GetShiftWeekPublication;

final readonly class GetShiftWeekPublicationQuery
{
    public function __construct(
        public string $tenantId,
        /** Montag der Planwoche "YYYY-MM-DD" */
        public string $weekStart,
    ) {}
}
