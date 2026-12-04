<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Shift;

use App\Module\Shift\Domain\Compliance\PlannedShift;
use App\Module\Shift\Domain\Compliance\ShiftPlanComplianceChecker;
use App\Module\Shift\Domain\Compliance\ShiftPlanViolation;
use App\Module\Shift\Domain\Entity\ShiftEntry;
use App\Module\Tenant\Domain\Entity\Tenant;
use PHPUnit\Framework\TestCase;

/**
 * Plan-Prüfung nach Arbeitszeitgesetz: Höchstarbeitszeit (mit unterstellter
 * Pflichtpause), Ruhezeit mit Gastro-Ausnahme (10–11 Std. nur Hinweis) und
 * Überlappung über Mitternacht.
 */
final class ShiftPlanComplianceCheckerTest extends TestCase
{
    private ShiftPlanComplianceChecker $checker;

    protected function setUp(): void
    {
        $this->checker = new ShiftPlanComplianceChecker();
    }

    private function shift(string $date, string $start, string $end, string $employee = 'emp-1'): PlannedShift
    {
        $shift = PlannedShift::fromValues($employee, new \DateTimeImmutable($date), $start, $end);
        self::assertNotNull($shift);

        return $shift;
    }

    /** @return list<string> */
    private function codes(PlannedShift ...$shifts): array
    {
        return array_map(static fn (ShiftPlanViolation $v) => $v->code, $this->checker->check($shifts));
    }

    public function testNormaleWocheOhneHinweis(): void
    {
        $this->assertSame([], $this->codes(
            $this->shift('2026-12-07', '07:00', '15:00'),
            $this->shift('2026-12-08', '07:00', '15:00'),
            $this->shift('2026-12-09', '15:00', '23:00'),
        ));
    }

    public function testZehnStundenFuenfundvierzigSindMitPflichtpauseNochZulaessig(): void
    {
        // 10:45 brutto − 45 Min. Pause = genau 10 Std.
        $this->assertSame([], $this->codes($this->shift('2026-12-07', '07:00', '17:45')));
    }

    public function testUeberZehnStundenNettoIstVerstoss(): void
    {
        $violations = $this->checker->check([$this->shift('2026-12-07', '07:00', '18:00')]);

        $this->assertCount(1, $violations);
        $this->assertSame(ShiftPlanViolation::MAX_HOURS, $violations[0]->code);
        $this->assertSame(615, $violations[0]->minutes); // 11 Std. − 45 Min.
    }

    public function testSpaetDannFruehIstRuhezeitverstoss(): void
    {
        $violations = $this->checker->check([
            $this->shift('2026-12-07', '15:00', '23:00'),
            $this->shift('2026-12-08', '07:00', '15:00'),
        ]);

        $this->assertCount(1, $violations);
        $this->assertSame(ShiftPlanViolation::REST_PERIOD, $violations[0]->code);
        $this->assertSame('2026-12-08', $violations[0]->date, 'Hinweis hängt an der späteren Schicht');
        $this->assertSame(480, $violations[0]->minutes);
    }

    public function testZehnBisElfStundenRuhezeitIstNurGastroHinweis(): void
    {
        $this->assertSame([ShiftPlanViolation::REST_PERIOD_SHORTENED], $this->codes(
            $this->shift('2026-12-07', '12:00', '22:00'),
            $this->shift('2026-12-08', '08:30', '14:00'), // 10:30 Std. Ruhe
        ));
    }

    public function testGenauElfStundenRuhezeitIstOk(): void
    {
        $this->assertSame([], $this->codes(
            $this->shift('2026-12-07', '12:00', '22:00'),
            $this->shift('2026-12-08', '09:00', '15:00'),
        ));
    }

    public function testNachtschichtUeberlapptMitFolgeschicht(): void
    {
        $violations = $this->checker->check([
            $this->shift('2026-12-07', '23:00', '07:00'),
            $this->shift('2026-12-08', '06:00', '12:00'),
        ]);

        $this->assertSame(ShiftPlanViolation::OVERLAP, $violations[0]->code);
        $this->assertSame(60, $violations[0]->minutes);
    }

    public function testMitarbeiterWerdenGetrenntGeprueft(): void
    {
        $this->assertSame([], $this->codes(
            $this->shift('2026-12-07', '15:00', '23:00', 'emp-1'),
            $this->shift('2026-12-08', '07:00', '15:00', 'emp-2'),
        ));
    }

    public function testReihenfolgeDerEingabeSpieltKeineRolle(): void
    {
        $this->assertSame([ShiftPlanViolation::REST_PERIOD], $this->codes(
            $this->shift('2026-12-08', '07:00', '15:00'),
            $this->shift('2026-12-07', '15:00', '23:00'),
        ));
    }

    public function testNachtschichtDauertUeberMitternacht(): void
    {
        $this->assertSame(480, $this->shift('2026-12-07', '23:00', '07:00')->grossMinutes());
    }

    public function testZeitumstellungZaehltEchteStunden(): void
    {
        // Nacht 24./25.10.2026: Uhren werden um 3 Uhr auf 2 Uhr zurückgestellt → 9 echte Stunden.
        $this->assertSame(540, $this->shift('2026-10-24', '23:00', '07:00')->grossMinutes());
    }

    public function testPflichtpausenWerdenAbgezogen(): void
    {
        $this->assertSame(360, $this->shift('2026-12-07', '08:00', '14:00')->netMinutes(), 'bis 6 Std. keine Pause');
        $this->assertSame(450, $this->shift('2026-12-07', '08:00', '16:00')->netMinutes(), '8 Std. − 30 Min.');
        $this->assertSame(555, $this->shift('2026-12-07', '08:00', '18:00')->netMinutes(), '10 Std. − 45 Min.');
    }

    public function testAbwesenheitUndFehlendeZeitenSindKeineArbeitszeit(): void
    {
        $tenant = new Tenant('Testrestaurant', 'testrestaurant');
        $date   = new \DateTimeImmutable('2026-12-07');

        $this->assertNull(PlannedShift::fromEntry(new ShiftEntry($tenant, 'emp-1', $date, 'vacation', '08:00', '16:00')));
        $this->assertNull(PlannedShift::fromEntry(new ShiftEntry($tenant, 'emp-1', $date, 'early', null, null)));
        $this->assertNull(PlannedShift::fromEntry(new ShiftEntry($tenant, 'emp-1', $date, 'early', 'kaputt', '16:00')));
        $this->assertNotNull(PlannedShift::fromEntry(new ShiftEntry($tenant, 'emp-1', $date, 'early', '08:00', '16:00')));
    }
}
