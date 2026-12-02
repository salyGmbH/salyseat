<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Query\PrepareDatevExport;

final readonly class PrepareDatevExportQuery
{
    public function __construct(
        public string $tenantId,
        /** Abrechnungsmonat "YYYY-MM" */
        public string $month,
    ) {}
}
