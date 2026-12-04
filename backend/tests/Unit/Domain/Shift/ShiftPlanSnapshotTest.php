<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Shift;

use App\Module\Shift\Application\ShiftDateRange;
use App\Module\Shift\Domain\Entity\ShiftEntry;
use App\Module\Shift\Domain\Entity\ShiftPlanPublication;
use App\Module\Shift\Domain\Publication\ShiftPlanSnapshot;
use App\Module\Tenant\Domain\Entity\Tenant;
use PHPUnit\Framework\TestCase;

/**
 * Wer bekommt beim erneuten Veröffentlichen eine Mail? Nur, wessen Einträge
 * sich seit dem letzten Stand unterscheiden.
 */
final class ShiftPlanSnapshotTest extends TestCase
{
    private Tenant $tenant;

    protected function setUp(): void
    {
        $this->tenant = new Tenant('Testrestaurant', 'testrestaurant');
    }

    private function entry(string $employee, string $date, string $type = 'early', ?string $start = '07:00', ?string $end = '15:00', ?string $note = null): ShiftEntry
    {
        return new ShiftEntry($this->tenant, $employee, new \DateTimeImmutable($date), $type, $start, $end, $note);
    }

    public function testUnveraenderterStandHatKeineBetroffenen(): void
    {
        $a = ShiftPlanSnapshot::fromShifts([$this->entry('anna', '2026-12-07'), $this->entry('ben', '2026-12-07')]);
        // gleiche Einträge, andere Reihenfolge
        $b = ShiftPlanSnapshot::fromShifts([$this->entry('ben', '2026-12-07'), $this->entry('anna', '2026-12-07')]);

        $this->assertSame([], $a->changedEmployeeIds($b));
    }

    public function testGeaenderteZeitNotizHinzugefuegtUndEntferntZaehlen(): void
    {
        $old = ShiftPlanSnapshot::fromShifts([
            $this->entry('anna', '2026-12-07'),
            $this->entry('ben', '2026-12-07'),
            $this->entry('cem', '2026-12-07'),
        ]);
        $new = ShiftPlanSnapshot::fromShifts([
            $this->entry('anna', '2026-12-07', 'early', '08:00', '15:00'), // Zeit geändert
            $this->entry('ben', '2026-12-07', 'early', '07:00', '15:00', 'Inventur'), // Notiz
            $this->entry('dora', '2026-12-07'),                             // neu
            // cem entfernt
        ]);

        $this->assertSame(['anna', 'ben', 'cem', 'dora'], $old->changedEmployeeIds($new));
    }

    public function testSnapshotUeberstehtJsonSpeicherung(): void
    {
        $snapshot = ShiftPlanSnapshot::fromShifts([$this->entry('anna', '2026-12-07'), $this->entry('anna', '2026-12-07', 'vacation', null, null)]);
        $restored = ShiftPlanSnapshot::fromArray(json_decode(json_encode($snapshot->toArray()), true));

        $this->assertSame([], $snapshot->changedEmployeeIds($restored));
        $this->assertSame(['anna'], $restored->employeeIds());
    }

    public function testVeroeffentlichungNurAbMontag(): void
    {
        $this->expectException(\DomainException::class);
        new ShiftPlanPublication($this->tenant, new \DateTimeImmutable('2026-12-05'), ShiftPlanSnapshot::fromShifts([]), new \DateTimeImmutable(), null);
    }

    public function testPlanwocheUndZeitraum(): void
    {
        $week = ShiftDateRange::week('2026-12-07');
        $this->assertSame('2026-12-13', $week->to->format('Y-m-d'));
        $this->assertSame('KW 50 (07.12.–13.12.2026)', $week->weekLabel());

        $range = ShiftDateRange::fromStrings('2026-11-30', '2026-12-06');
        $this->assertSame(['2026-11', '2026-12'], $range->months());
        $this->assertTrue($range->contains('2026-12-01'));
        $this->assertFalse($range->contains('2026-12-07'));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function invalidRanges(): iterable
    {
        yield 'kein Datum'      => ['heute', '2026-12-07'];
        yield 'falsches Format' => ['2026-2-05', '2026-12-07'];
        yield 'Ende vor Start'  => ['2026-12-07', '2026-12-06'];
        yield 'zu lang'         => ['2026-01-01', '2026-12-31'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRanges')]
    public function testUngueltigeZeitraeumeWerdenAbgelehnt(string $from, string $to): void
    {
        $this->expectException(\DomainException::class);
        ShiftDateRange::fromStrings($from, $to);
    }

    public function testWocheMussAmMontagBeginnen(): void
    {
        $this->expectException(\DomainException::class);
        ShiftDateRange::week('2026-12-05'); // Samstag
    }
}
