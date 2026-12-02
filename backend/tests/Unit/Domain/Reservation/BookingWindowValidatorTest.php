<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Reservation;

use App\Module\Reservation\Domain\Service\BookingWindowValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BookingWindowValidatorTest extends TestCase
{
    private BookingWindowValidator $v;
    private \DateTimeImmutable $now;

    /** Montag 2026-11-23 12:00 (Ortszeit) */
    protected function setUp(): void
    {
        $this->v   = new BookingWindowValidator();
        $this->now = new \DateTimeImmutable('2026-11-23 12:00:00', new \DateTimeZone('Europe/Berlin'));
    }

    private function at(string $dateTime): \DateTimeImmutable
    {
        return new \DateTimeImmutable($dateTime, new \DateTimeZone('Europe/Berlin'));
    }

    /** @return array{open: bool, open_time: ?string, close_time: ?string, breaks: array<int, array{from: string, to: string}>} */
    private function openDay(string $from = '11:00', string $to = '22:00', array $breaks = []): array
    {
        return ['open' => true, 'open_time' => $from, 'close_time' => $to, 'breaks' => $breaks];
    }

    private function assertRejected(string $startsAt, array $day, array $functional = [], ?string $messagePart = null): void
    {
        try {
            $this->v->assertGuestBookable($this->at($startsAt), $day, $functional, $this->now);
        } catch (\DomainException $e) {
            if ($messagePart !== null) {
                self::assertStringContainsString($messagePart, $e->getMessage());
            }
            self::assertNotSame('', $e->getMessage());

            return;
        }
        self::fail("Buchung um $startsAt hätte abgelehnt werden müssen.");
    }

    // ── Dauer ────────────────────────────────────────────────────────────────

    #[DataProvider('durations')]
    public function testDuration(?int $minutes, bool $admin, bool $ok): void
    {
        if (!$ok) {
            $this->expectException(\DomainException::class);
        }
        $this->v->assertDurationSane($minutes, $admin);
        self::assertTrue($ok);
    }

    /** @return iterable<string, array{0: ?int, 1: bool, 2: bool}> */
    public static function durations(): iterable
    {
        yield 'keine Angabe → Default'   => [null, false, true];
        yield 'Gast 120 min'            => [120, false, true];
        yield 'Gast 480 min (Maximum)'  => [480, false, true];
        yield 'Gast 481 min'            => [481, false, false];
        yield 'Gast 100000 min'         => [100000, false, false];
        yield 'Gast 0 min'              => [0, false, false];
        yield 'Gast negativ'            => [-30, false, false];
        yield 'Admin 600 min'           => [600, true, true];
        yield 'Admin 1440 min'          => [1440, true, true];
        yield 'Admin 100000 min'        => [100000, true, false];
    }

    // ── Vergangenheit / Vorlauf ──────────────────────────────────────────────

    public function testPastIsRejected(): void
    {
        $this->assertRejected('2026-11-23 11:00', $this->openDay(), [], 'Vergangenheit');
        $this->assertRejected('2025-01-01 19:00', $this->openDay(), [], 'Vergangenheit');
    }

    public function testSlightlyPastWithinGraceIsAccepted(): void
    {
        // 5 min in der Vergangenheit: Gast hat das Formular länger offen gehabt.
        $this->v->assertGuestBookable($this->at('2026-11-23 11:55'), $this->openDay(), ['mindestvorlaufMinuten' => 0], $this->now);
        $this->addToAssertionCount(1);
    }

    public function testMinimumLeadTimeAppliesToday(): void
    {
        // Jetzt 12:00, Vorlauf 120 min → 13:00 zu knapp, 14:00 ok.
        $this->assertRejected('2026-11-23 13:00', $this->openDay(), ['mindestvorlaufMinuten' => 120], 'Online-Reservierung');
        $this->v->assertGuestBookable($this->at('2026-11-23 14:00'), $this->openDay(), ['mindestvorlaufMinuten' => 120], $this->now);
        $this->addToAssertionCount(1);
    }

    public function testLeadTimeToleranceForFormTime(): void
    {
        // Vorlauf 60 → 13:00 exakt ok; 12:55 (5 min zu früh) durch Toleranz noch ok; 12:40 nicht mehr.
        $this->v->assertGuestBookable($this->at('2026-11-23 12:55'), $this->openDay(), ['mindestvorlaufMinuten' => 60], $this->now);
        $this->assertRejected('2026-11-23 12:40', $this->openDay(), ['mindestvorlaufMinuten' => 60]);
    }

    public function testDefaultLeadTimeIsSixtyMinutes(): void
    {
        $this->assertRejected('2026-11-23 12:30', $this->openDay());
    }

    public function testLeadTimeDoesNotApplyToFutureDays(): void
    {
        // Wie im Widget nur am heutigen Tag.
        $this->v->assertGuestBookable($this->at('2026-11-24 11:00'), $this->openDay(), ['mindestvorlaufMinuten' => 1440], $this->now);
        $this->addToAssertionCount(1);
    }

    // ── Vorausbuchung ────────────────────────────────────────────────────────

    public function testAdvanceLimitInDays(): void
    {
        $functional = ['vorausbuchungEinheit' => 'tage', 'vorausbuchungWert' => 14];
        $this->v->assertGuestBookable($this->at('2026-12-07 19:00'), $this->openDay(), $functional, $this->now);
        $this->assertRejected('2026-12-08 19:00', $this->openDay(), $functional, '07.12.2026');
    }

    public function testAdvanceLimitInMonthsDefaultsToTwelve(): void
    {
        $this->v->assertGuestBookable($this->at('2027-11-23 19:00'), $this->openDay(), [], $this->now);
        $this->assertRejected('2027-11-24 19:00', $this->openDay());
    }

    // ── Öffnungszeiten / Schließtage ─────────────────────────────────────────

    public function testClosedDayIsRejected(): void
    {
        $this->assertRejected('2026-11-24 19:00', ['open' => false, 'open_time' => null, 'close_time' => null, 'breaks' => []], [], 'geschlossen');
    }

    #[DataProvider('times')]
    public function testOpeningHours(string $time, bool $ok): void
    {
        $day = $this->openDay('11:00', '22:00', [['from' => '15:00', 'to' => '17:00']]);
        if ($ok) {
            $this->v->assertGuestBookable($this->at("2026-11-24 $time"), $day, [], $this->now);
            $this->addToAssertionCount(1);
        } else {
            $this->assertRejected("2026-11-24 $time", $day);
        }
    }

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function times(): iterable
    {
        yield 'nachts um 03:00'        => ['03:00', false];
        yield 'kurz vor Öffnung'       => ['10:30', false];
        yield 'genau Öffnungszeit'     => ['11:00', true];
        yield 'mittags'                => ['13:00', true];
        yield 'Pausenbeginn'           => ['15:00', false];
        yield 'mitten in der Pause'    => ['16:30', false];
        yield 'Pausenende'             => ['17:00', true];
        yield 'letzter Slot'           => ['21:30', true];
        yield 'genau Schließzeit'      => ['22:00', false];
        yield 'nach Schließzeit'       => ['23:30', false];
    }

    public function testWithoutConfiguredHoursWidgetDefaultsApply(): void
    {
        // Keine Öffnungszeiten gepflegt (null) → wie im Widget 10:00–23:00.
        $day = ['open' => true, 'open_time' => null, 'close_time' => null, 'breaks' => []];
        $this->v->assertGuestBookable($this->at('2026-11-24 10:00'), $day, [], $this->now);
        $this->assertRejected('2026-11-24 09:30', $day);
        $this->assertRejected('2026-11-24 23:00', $day);
    }
}
