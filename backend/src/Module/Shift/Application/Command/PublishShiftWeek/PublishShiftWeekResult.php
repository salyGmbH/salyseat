<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Command\PublishShiftWeek;

final readonly class PublishShiftWeekResult
{
    /**
     * @param bool         $firstPublication  erste Veröffentlichung dieser Woche
     * @param bool         $unchanged         erneut veröffentlicht ohne Änderung → nichts getan
     * @param list<string> $notified          Namen, an die eine Mail ging
     * @param list<string> $skipped           betroffene Namen ohne E-Mail-Adresse / inaktiv
     */
    public function __construct(
        public string $weekLabel,
        public bool $firstPublication,
        public bool $unchanged,
        public array $notified,
        public array $skipped,
    ) {}
}
