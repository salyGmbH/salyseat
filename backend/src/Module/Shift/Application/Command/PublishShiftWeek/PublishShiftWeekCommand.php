<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Command\PublishShiftWeek;

final readonly class PublishShiftWeekCommand
{
    public function __construct(
        public string $tenantId,
        /** Montag der Planwoche "YYYY-MM-DD" */
        public string $weekStart,
        /** Betroffene Mitarbeiter per Mail benachrichtigen */
        public bool $notify,
        /** Anzeigename "veröffentlicht von …" (Mitarbeiter oder Login-Konto) */
        public ?string $publishedBy,
    ) {}
}
