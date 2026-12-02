<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Reservation;

use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Reservation\Domain\Entity\ReservationStatus;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Venue\Domain\Entity\Venue;
use PHPUnit\Framework\TestCase;

final class ReservationCleanupTest extends TestCase
{
    private function makeReservation(): Reservation
    {
        $venue = new Venue(new Tenant('Test-Restaurant', 'test-restaurant'), 'Hauptraum', 'restaurant');

        return new Reservation(
            venue:      $venue,
            guestName:  'Max Mustermann',
            guestEmail: 'max@example.com',
            partySize:  4,
            startsAt:   new \DateTimeImmutable('2026-11-30 19:00:00'),
            endsAt:     new \DateTimeImmutable('2026-11-30 21:00:00'),
        );
    }

    public function testStartCleanupStampsCheckoutTime(): void
    {
        $r = $this->makeReservation();
        self::assertNull($r->getCheckedOutAt());

        $before = new \DateTimeImmutable();
        $r->startCleanup();

        self::assertSame(ReservationStatus::CLEANUP, $r->getStatus());
        self::assertNotNull($r->getCheckedOutAt());
        self::assertGreaterThanOrEqual($before, $r->getCheckedOutAt());
    }

    public function testRepeatedStartCleanupKeepsOriginalTimestamp(): void
    {
        $r = $this->makeReservation();
        $r->startCleanup();
        $first = $r->getCheckedOutAt();

        usleep(1_100_000);
        $r->startCleanup();

        // Doppelklick / zweites Admin-Fenster darf die Clean-up-Uhr nicht zurücksetzen.
        self::assertEquals($first, $r->getCheckedOutAt());
    }

    public function testSeatAndReopenResetCheckoutTime(): void
    {
        $r = $this->makeReservation();
        $r->startCleanup();
        $r->seat();
        self::assertNull($r->getCheckedOutAt());

        $r->startCleanup();
        $r->reopen();
        self::assertNull($r->getCheckedOutAt());
    }

    public function testCompleteKeepsCheckoutTime(): void
    {
        $r = $this->makeReservation();
        $r->startCleanup();
        $r->complete();

        self::assertNotNull($r->getCheckedOutAt());
    }
}
