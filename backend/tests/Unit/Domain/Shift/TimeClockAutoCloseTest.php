<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Shift;

use App\Module\Shift\Domain\Entity\TimeClockEntry;
use App\Module\Tenant\Domain\Entity\Tenant;
use PHPUnit\Framework\TestCase;

/**
 * Vergessenes Ausstempeln: automatisch beenden ist nur eine Annahme — der
 * Eintrag muss danach zu prüfen sein, Pausen müssen konsistent bleiben und
 * jede spätere Änderung steht im Verlauf (Original geht nie verloren).
 */
final class TimeClockAutoCloseTest extends TestCase
{
    private function entry(string $clockIn = '2026-12-07 07:00'): TimeClockEntry
    {
        return new TimeClockEntry(new Tenant('Testrestaurant', 'testrestaurant'), 'emp-1', new \DateTimeImmutable($clockIn));
    }

    private function d(string $s): \DateTimeImmutable { return new \DateTimeImmutable($s); }

    public function testAutoCloseSetztEndeUndMarkiertZurPruefung(): void
    {
        $e = $this->entry();
        $e->autoClose($this->d('2026-12-07 15:00'), TimeClockEntry::AUTO_CLOSE_PLANNED_END, $this->d('2026-12-07 19:00'));

        $this->assertFalse($e->isOpen());
        $this->assertEquals($this->d('2026-12-07 15:00'), $e->getClockOutAt());
        $this->assertTrue($e->needsReview());
        $this->assertSame(TimeClockEntry::AUTO_CLOSE_PLANNED_END, $e->getAutoCloseReason());
        $this->assertSame(480, $e->netWorkedMinutes());
    }

    public function testAutoCloseBeendetLaufendePauseUndKappt(): void
    {
        $e = $this->entry();
        $e->startPause($this->d('2026-12-07 14:30')); // Pause vergessen zu beenden
        $e->autoClose($this->d('2026-12-07 15:00'), TimeClockEntry::AUTO_CLOSE_PLANNED_END, $this->d('2026-12-07 19:00'));

        $this->assertFalse($e->isOnPause());
        $this->assertSame(30, $e->pauseMinutes());
        $this->assertSame(450, $e->netWorkedMinutes());
    }

    public function testPauseNachDemEndeEntfaellt(): void
    {
        $e = $this->entry();
        $e->startPause($this->d('2026-12-07 16:00'));
        $e->autoClose($this->d('2026-12-07 15:00'), TimeClockEntry::AUTO_CLOSE_PLANNED_END, $this->d('2026-12-07 19:00'));

        $this->assertSame([], $e->getPauses());
    }

    public function testEndeVorDemEinstempelnWirdAufEinstempelnBegrenzt(): void
    {
        $e = $this->entry('2026-12-07 16:00'); // kam nach dem geplanten Ende
        $e->autoClose($this->d('2026-12-07 15:00'), TimeClockEntry::AUTO_CLOSE_PLANNED_END, $this->d('2026-12-08 05:00'));

        $this->assertEquals($this->d('2026-12-07 16:00'), $e->getClockOutAt());
    }

    public function testBereitsBeendeterEintragWirdNichtAutomatischBeendet(): void
    {
        $e = $this->entry();
        $e->clockOut($this->d('2026-12-07 15:10'));

        $this->expectException(\DomainException::class);
        $e->autoClose($this->d('2026-12-07 15:00'), TimeClockEntry::AUTO_CLOSE_PLANNED_END, $this->d('2026-12-07 19:00'));
    }

    public function testMitarbeiterAngabeUebernimmtZeitBleibtAberZuPruefen(): void
    {
        $e = $this->entry();
        $e->autoClose($this->d('2026-12-07 19:00'), TimeClockEntry::AUTO_CLOSE_MAX_DURATION, $this->d('2026-12-07 19:00'));
        $e->reportClockOut($this->d('2026-12-07 16:30'), 'Lena Vogel', $this->d('2026-12-08 08:00'));

        $this->assertEquals($this->d('2026-12-07 16:30'), $e->getClockOutAt());
        $this->assertTrue($e->needsReview());
        $c = $e->getCorrections()[0];
        $this->assertSame('self_report', $c['kind']);
        $this->assertSame('Lena Vogel', $c['by']);
        $this->assertSame($this->d('2026-12-07 19:00')->format(\DateTimeInterface::ATOM), $c['clock_out']['from']);
    }

    public function testMitarbeiterAngabeNurEinmal(): void
    {
        $e = $this->entry();
        $e->autoClose($this->d('2026-12-07 19:00'), TimeClockEntry::AUTO_CLOSE_MAX_DURATION, $this->d('2026-12-07 19:00'));
        $e->reportClockOut($this->d('2026-12-07 16:30'), 'Lena', $this->d('2026-12-08 08:00'));

        $this->expectException(\DomainException::class);
        $e->reportClockOut($this->d('2026-12-07 17:30'), 'Lena', $this->d('2026-12-08 08:00'));
    }

    public function testMitarbeiterAngabeNurBeiAutomatischBeendeten(): void
    {
        $e = $this->entry();
        $e->clockOut($this->d('2026-12-07 15:00'));

        $this->expectException(\DomainException::class);
        $e->reportClockOut($this->d('2026-12-07 16:30'), 'Lena', $this->d('2026-12-08 08:00'));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function invalidRanges(): iterable
    {
        yield 'Ende vor Beginn'   => ['2026-12-07 07:00', '2026-12-07 06:00'];
        yield 'Ende in Zukunft'   => ['2026-12-07 07:00', '2026-12-08 10:00'];
        yield 'mehr als 24 Std.'  => ['2026-12-06 06:00', '2026-12-07 07:00'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRanges')]
    public function testUngueltigeKorrekturWirdAbgelehnt(string $in, string $out): void
    {
        $e = $this->entry();
        $e->clockOut($this->d('2026-12-07 15:00'));

        $this->expectException(\DomainException::class);
        $e->correct($this->d($in), $this->d($out), 'Chefin', null, $this->d('2026-12-08 08:00'));
    }

    public function testKorrekturDurchLeitungIstGeprueftUndProtokolliert(): void
    {
        $e = $this->entry();
        $e->autoClose($this->d('2026-12-07 15:00'), TimeClockEntry::AUTO_CLOSE_PLANNED_END, $this->d('2026-12-07 19:00'));
        $e->correct($this->d('2026-12-07 07:15'), $this->d('2026-12-07 16:00'), 'Chefin', 'laut Kassenbericht', $this->d('2026-12-08 09:00'));

        $this->assertSame(TimeClockEntry::REVIEW_CONFIRMED, $e->getReviewStatus());
        $this->assertEquals($this->d('2026-12-07 07:15'), $e->getClockInAt());
        $c = $e->getCorrections()[0];
        $this->assertSame('correction', $c['kind']);
        $this->assertSame('laut Kassenbericht', $c['reason']);
        $this->assertNotNull($c['clock_in']);
        $this->assertNotNull($c['clock_out']);
    }

    public function testGleicheMinuteGiltAlsUnveraendert(): void
    {
        $e = $this->entry('2026-12-07 07:00:47');
        $e->clockOut($this->d('2026-12-07 15:00:12'));
        $e->correct($this->d('2026-12-07 07:00'), $this->d('2026-12-07 15:30'), 'Chefin', null, $this->d('2026-12-08 09:00'));

        $this->assertEquals($this->d('2026-12-07 07:00:47'), $e->getClockInAt(), 'Sekunden bleiben erhalten');
        $this->assertNull($e->getCorrections()[0]['clock_in'], 'Beginn nicht als Änderung protokolliert');

        $this->expectException(\DomainException::class);
        $e->correct($this->d('2026-12-07 07:00'), $this->d('2026-12-07 15:30'), 'Chefin', null, $this->d('2026-12-08 09:00'));
    }

    public function testKorrekturHaeltPausenImZeitraum(): void
    {
        $e = $this->entry();
        $e->startPause($this->d('2026-12-07 12:00'));
        $e->endPause($this->d('2026-12-07 12:30'));
        $e->clockOut($this->d('2026-12-07 15:00'));
        $e->correct($this->d('2026-12-07 07:00'), $this->d('2026-12-07 12:15'), 'Chefin', null, $this->d('2026-12-08 09:00'));

        $this->assertSame(15, $e->pauseMinutes());
        $this->assertNull($e->getReviewStatus(), 'normaler Eintrag wird durch Korrektur nicht "zu prüfen"');
    }

    public function testLoeschenNurMitGrundUndProtokolliert(): void
    {
        $e = $this->entry();
        $e->clockOut($this->d('2026-12-09 06:00')); // 47 Std. — Fehlstempelung

        try {
            $e->delete('Chefin', '  ', $this->d('2026-12-09 09:00'));
            $this->fail('Löschen ohne Grund muss scheitern');
        } catch (\DomainException) {}

        $e->delete('Chefin', 'Doppelt gestempelt', $this->d('2026-12-09 09:00'));
        $this->assertTrue($e->isDeleted());
        $c = $e->getCorrections()[0];
        $this->assertSame('delete', $c['kind']);
        $this->assertSame('Doppelt gestempelt', $c['reason']);
    }

    public function testGeloeschterEintragIstNichtMehrAenderbar(): void
    {
        $e = $this->entry();
        $e->autoClose($this->d('2026-12-07 15:00'), TimeClockEntry::AUTO_CLOSE_PLANNED_END, $this->d('2026-12-07 19:00'));
        $e->delete('Chefin', 'Fehlstempelung', $this->d('2026-12-08 09:00'));

        $this->assertFalse($e->needsReview(), 'gelöscht muss nicht mehr geprüft werden');
        $this->expectException(\DomainException::class);
        $e->correct($this->d('2026-12-07 07:00'), $this->d('2026-12-07 12:00'), 'Chefin', null, $this->d('2026-12-08 09:00'));
    }

    public function testOffenenEintragNichtLoeschen(): void
    {
        $this->expectException(\DomainException::class);
        $this->entry()->delete('Chefin', 'Grund', $this->d('2026-12-08 09:00'));
    }

    public function testBestaetigen(): void
    {
        $e = $this->entry();
        $e->autoClose($this->d('2026-12-07 15:00'), TimeClockEntry::AUTO_CLOSE_PLANNED_END, $this->d('2026-12-07 19:00'));
        $e->confirmReview('Chefin', $this->d('2026-12-08 09:00'));

        $this->assertSame(TimeClockEntry::REVIEW_CONFIRMED, $e->getReviewStatus());
        $this->assertSame('confirm', $e->getCorrections()[0]['kind']);

        $this->expectException(\DomainException::class);
        $e->confirmReview('Chefin', $this->d('2026-12-08 09:00'));
    }
}
