<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Query\CheckShiftPlanCompliance;

final readonly class CheckShiftPlanComplianceQuery
{
    public function __construct(
        public string $tenantId,
        /** Erster angezeigter Tag "YYYY-MM-DD" */
        public string $from,
        /** Letzter angezeigter Tag "YYYY-MM-DD" (inklusive) */
        public string $to,
    ) {}
}
