<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Shift;

use App\Module\Shift\Domain\WorkingTimeComplianceChecker;
use PHPUnit\Framework\TestCase;

/**
 * Deckt die §5-ArbZG-Ruhezeitprüfung ab: eine kurze Pause innerhalb derselben
 * Schicht (z. B. Mittagspause per Aus-/Wiedereinstempeln) darf NICHT als
 * Ruhezeitverstoß gemeldet werden — nur eine echte, zu kurze Lücke zwischen
 * zwei eigenständigen Arbeitseinsätzen (z. B. Feierabend bis Frühschicht am
 * nächsten Tag).
 */
final class WorkingTimeComplianceCheckerTest extends TestCase
{
    private WorkingTimeComplianceChecker $checker;

    protected function setUp(): void
    {
        $this->checker = new WorkingTimeComplianceChecker();
    }

    public function testKurzePauseLoestKeinenRuhezeitverstossAus(): void
    {
        $clockOut = new \DateTimeImmutable('2026-11-16 12:00:00');
        $clockIn  = new \DateTimeImmutable('2026-11-16 12:30:00'); // 30 Min. Mittagspause

        $violations = $this->checker->check(0, $clockIn, $clockOut);

        $this->assertNotContains('rest_period', $violations);
    }

    public function testLueckeUnterhalbDerPausenschwelleLoestKeinenVerstossAus(): void
    {
        $clockOut = new \DateTimeImmutable('2026-11-16 14:00:00');
        $clockIn  = new \DateTimeImmutable('2026-11-16 17:59:00'); // knapp unter 4 Std.

        $violations = $this->checker->check(0, $clockIn, $clockOut);

        $this->assertNotContains('rest_period', $violations);
    }

    public function testZuKurzeRuhezeitZwischenZweiEinsaetzenLoestVerstossAus(): void
    {
        $clockOut = new \DateTimeImmutable('2026-11-16 23:00:00'); // Feierabend Spätschicht
        $clockIn  = new \DateTimeImmutable('2026-11-17 07:00:00'); // Frühschicht, nur 8 Std. Ruhezeit

        $violations = $this->checker->check(0, $clockIn, $clockOut);

        $this->assertContains('rest_period', $violations);
    }

    public function testAusreichendeRuhezeitLoestKeinenVerstossAus(): void
    {
        $clockOut = new \DateTimeImmutable('2026-11-16 22:00:00');
        $clockIn  = new \DateTimeImmutable('2026-11-17 09:00:00'); // 11 Std. Ruhezeit

        $violations = $this->checker->check(0, $clockIn, $clockOut);

        $this->assertNotContains('rest_period', $violations);
    }

    public function testKeinVorherigerCheckoutBedeutetKeinenVerstoss(): void
    {
        $violations = $this->checker->check(0, new \DateTimeImmutable(), null);

        $this->assertNotContains('rest_period', $violations);
    }

    // ── §4 Ruhepausen: jetzt gegen NETTO-Arbeitszeit (Brutto minus erfasste Pause) ──

    public function testOhneErfassteRuhezeitVerhaeltSichWieBruttoDauer(): void
    {
        // 6h40 Brutto, keine Pause erfasst (z. B. altes Verhalten oder Pause-Button
        // nicht genutzt) — Netto == Brutto, wie vor Einführung der Pausenerfassung.
        $violations = $this->checker->check(400, new \DateTimeImmutable(), null);

        $this->assertContains('missing_break_30', $violations);
    }

    public function testAusreichendeErfassteVierzigMinutenPauseVermeidetMissingBreak30(): void
    {
        // 6h40 Brutto, davon 30 Min. echte Pause -> 6h10 Netto, aber 30 Min. Pause
        // erfüllt die §4-Anforderung ab 6h Arbeit.
        $violations = $this->checker->check(400, new \DateTimeImmutable(), null, pauseMinutesTaken: 30);

        $this->assertNotContains('missing_break_30', $violations);
    }

    public function testZuKurzePauseBeiLangerSchichtLoestMissingBreak45Aus(): void
    {
        // 10h Brutto, nur 30 Min. Pause erfasst -> Netto 9h30, braucht ab 9h
        // Netto-Arbeit 45 Min. Pause, hat aber nur 30.
        $violations = $this->checker->check(600, new \DateTimeImmutable(), null, pauseMinutesTaken: 30);

        $this->assertContains('missing_break_45', $violations);
    }

    public function testVolleFuenfundvierzigMinutenPauseBeiZehnStundenSchichtIstKonform(): void
    {
        $violations = $this->checker->check(600, new \DateTimeImmutable(), null, pauseMinutesTaken: 45);

        $this->assertNotContains('missing_break_30', $violations);
        $this->assertNotContains('missing_break_45', $violations);
    }

    public function testMaxHoursGreiftAufNettoArbeitszeit(): void
    {
        // 10h50 Brutto, keine Pause -> Netto über der 10h-Obergrenze (§3).
        $violations = $this->checker->check(650, new \DateTimeImmutable(), null, pauseMinutesTaken: 0);

        $this->assertContains('max_hours', $violations);
    }

    public function testAusreichendePauseDrueckNettoZeitUnterDieMaxHoursGrenze(): void
    {
        // Gleiche 10h50 Brutto, aber 60 Min. echte Pause -> Netto 9h50, unter der Grenze.
        $violations = $this->checker->check(650, new \DateTimeImmutable(), null, pauseMinutesTaken: 60);

        $this->assertNotContains('max_hours', $violations);
    }
}
