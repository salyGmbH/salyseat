<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Audit;

use App\Module\Availability\Application\Audit\OpeningHoursAuditFormatter;
use App\Module\Availability\Domain\Entity\OpeningHours;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Venue\Domain\Entity\Venue;
use PHPUnit\Framework\TestCase;

final class OpeningHoursAuditFormatterTest extends TestCase
{
    private Venue $venue;

    protected function setUp(): void
    {
        $this->venue = new Venue(new Tenant('Restaurant', 'restaurant'), 'Restaurant', 'restaurant');
    }

    private function day(int $weekday, ?string $open, ?string $close, ?array $breaks = null): OpeningHours
    {
        $oh = new OpeningHours($this->venue, $weekday);
        $oh->setOpen($open !== null);
        if ($open !== null) {
            $oh->setHours($open, $close);
            $oh->setBreaks($breaks);
        }

        return $oh;
    }

    public function testOnlyChangedDaysAreReported(): void
    {
        $before = OpeningHoursAuditFormatter::snapshot([$this->day(0, '12:00', '22:00'), $this->day(1, '12:00', '22:00')]);
        $after  = OpeningHoursAuditFormatter::snapshot([
            $this->day(0, '12:00', '22:00'),
            $this->day(1, '12:00', '22:00', [['from' => '15:00', 'to' => '17:00']]),
        ]);

        self::assertSame(
            ['weekday_1' => ['from' => '12:00–22:00', 'to' => '12:00–22:00 (Pause 15:00–17:00)']],
            OpeningHoursAuditFormatter::diff($before, $after),
        );
    }

    public function testClosingADay(): void
    {
        $before = OpeningHoursAuditFormatter::snapshot([$this->day(6, '11:00', '20:00')]);
        $after  = OpeningHoursAuditFormatter::snapshot([$this->day(6, null, null)]);

        self::assertSame(
            ['weekday_6' => ['from' => '11:00–20:00', 'to' => 'geschlossen']],
            OpeningHoursAuditFormatter::diff($before, $after),
        );
    }
}
