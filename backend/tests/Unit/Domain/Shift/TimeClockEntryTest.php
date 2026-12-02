<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Shift;

use App\Module\Shift\Domain\Entity\TimeClockEntry;
use App\Module\Tenant\Domain\Entity\Tenant;
use PHPUnit\Framework\TestCase;

/**
 * Deckt die Pause-Start/-Ende-Logik ab, die anstelle des reinen Zeitlücken-
 * Schwellenwerts eingeführt wurde: eine Pause ist jetzt ein expliziter Zustand
 * innerhalb einer offenen Schicht, kein separater Check-out. Check-out während
 * einer laufenden Pause muss verhindert werden, sonst bleibt der Zustand
 * inkonsistent (Pause "läuft" formal weiter, obwohl die Schicht schon zu Ende ist).
 */
final class TimeClockEntryTest extends TestCase
{
    private function makeEntry(): TimeClockEntry
    {
        $tenant = new Tenant('Testrestaurant', 'testrestaurant');

        return new TimeClockEntry($tenant, 'employee-1', new \DateTimeImmutable('2026-11-30 09:00:00'));
    }

    public function testStartPauseSetztIsOnPause(): void
    {
        $entry = $this->makeEntry();

        $entry->startPause(new \DateTimeImmutable('2026-11-30 12:00:00'));

        $this->assertTrue($entry->isOnPause());
    }

    public function testStartPauseWaehrendLaufenderPauseWirftException(): void
    {
        $entry = $this->makeEntry();
        $entry->startPause(new \DateTimeImmutable('2026-11-30 12:00:00'));

        $this->expectException(\DomainException::class);
        $entry->startPause(new \DateTimeImmutable('2026-11-30 12:05:00'));
    }

    public function testEndPauseOhneLaufendePauseWirftException(): void
    {
        $entry = $this->makeEntry();

        $this->expectException(\DomainException::class);
        $entry->endPause(new \DateTimeImmutable());
    }

    public function testEndPauseSchliesstLaufendePause(): void
    {
        $entry = $this->makeEntry();
        $entry->startPause(new \DateTimeImmutable('2026-11-30 12:00:00'));

        $entry->endPause(new \DateTimeImmutable('2026-11-30 12:30:00'));

        $this->assertFalse($entry->isOnPause());
    }

    public function testClockOutWaehrendLaufenderPauseWirftException(): void
    {
        $entry = $this->makeEntry();
        $entry->startPause(new \DateTimeImmutable('2026-11-30 12:00:00'));

        $this->expectException(\DomainException::class);
        $entry->clockOut(new \DateTimeImmutable('2026-11-30 17:00:00'));
    }

    public function testClockOutNachBeendeterPauseFunktioniert(): void
    {
        $entry = $this->makeEntry();
        $entry->startPause(new \DateTimeImmutable('2026-11-30 12:00:00'));
        $entry->endPause(new \DateTimeImmutable('2026-11-30 12:30:00'));

        $entry->clockOut(new \DateTimeImmutable('2026-11-30 17:00:00'));

        $this->assertFalse($entry->isOpen());
    }

    public function testPauseMinutesSummiertMehrereAbgeschlossenePausen(): void
    {
        $entry = $this->makeEntry();
        $entry->startPause(new \DateTimeImmutable('2026-11-30 11:00:00'));
        $entry->endPause(new \DateTimeImmutable('2026-11-30 11:15:00')); // 15 Min.
        $entry->startPause(new \DateTimeImmutable('2026-11-30 14:00:00'));
        $entry->endPause(new \DateTimeImmutable('2026-11-30 14:30:00')); // 30 Min.

        $this->assertSame(45, $entry->pauseMinutes());
    }

    public function testPauseMinutesZaehltLaufendePauseBisAsOf(): void
    {
        $entry = $this->makeEntry();
        $entry->startPause(new \DateTimeImmutable('2026-11-30 12:00:00'));

        $minutes = $entry->pauseMinutes(new \DateTimeImmutable('2026-11-30 12:20:00'));

        $this->assertSame(20, $minutes);
    }

    public function testCurrentPauseStartedAtOhneLaufendePauseIstNull(): void
    {
        $entry = $this->makeEntry();

        $this->assertNull($entry->currentPauseStartedAt());
    }

    public function testGetPausesOhnePausenIstLeeresArray(): void
    {
        $entry = $this->makeEntry();

        $this->assertSame([], $entry->getPauses());
    }
}
