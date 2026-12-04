<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Command\ReportForgottenClockOut;

final readonly class ReportForgottenClockOutCommand
{
    public function __construct(
        public string $tenantId,
        public string $entryId,
        /** Mitarbeiter, der gerade gestempelt hat — muss Inhaber des Eintrags sein */
        public string $employeeId,
        public string $employeeName,
        public \DateTimeImmutable $clockOut,
    ) {}
}
