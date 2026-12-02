<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Audit;

use App\Module\Reservation\Application\Audit\ReservationAuditSnapshot;
use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Venue\Domain\Entity\Venue;
use PHPUnit\Framework\TestCase;

final class ReservationAuditSnapshotTest extends TestCase
{
    private Venue $venue;

    protected function setUp(): void
    {
        $this->venue = new Venue(new Tenant('Restaurant', 'restaurant'), 'Saal', 'restaurant');
    }

    private function reservation(): Reservation
    {
        $r = new Reservation(
            venue:      $this->venue,
            guestName:  'Max Mustermann',
            guestEmail: 'max@example.com',
            partySize:  2,
            startsAt:   new \DateTimeImmutable('2026-12-02 19:00:00'),
            endsAt:     new \DateTimeImmutable('2026-12-02 21:00:00'),
        );
        $r->setTableNumber(4);

        return $r;
    }

    public function testNoChangesYieldsEmptyDiff(): void
    {
        $r = $this->reservation();

        // Dialog speichert alle Felder erneut mit identischen Werten → kein Audit-Eintrag.
        $before = ReservationAuditSnapshot::of($r);
        $r->updateDetails('Max Mustermann', 2, null, null, '', '');

        self::assertSame([], ReservationAuditSnapshot::diff($before, ReservationAuditSnapshot::of($r)));
    }

    public function testRecordsOnlyChangedFields(): void
    {
        $r      = $this->reservation();
        $before = ReservationAuditSnapshot::of($r);

        $r->updateDetails(
            guestName: null,
            partySize: 4,
            startsAt:  new \DateTimeImmutable('2026-12-02 19:30:00'),
            endsAt:    new \DateTimeImmutable('2026-12-02 21:30:00'),
            guestPhone: null,
            guestNotes: null,
        );
        $r->setTableNumber(7);

        $changes = ReservationAuditSnapshot::diff($before, ReservationAuditSnapshot::of($r));

        self::assertSame(['from' => 2, 'to' => 4], $changes['party_size']);
        self::assertSame(['from' => '2026-12-02 19:00', 'to' => '2026-12-02 19:30'], $changes['starts_at']);
        self::assertSame(['from' => [4], 'to' => [7]], $changes['tables']);
        // Dauer bleibt 120 min, Name unverändert → nicht im Diff.
        self::assertArrayNotHasKey('duration_minutes', $changes);
        self::assertArrayNotHasKey('guest_name', $changes);
    }

    public function testTableOrderDoesNotCountAsChange(): void
    {
        $r = $this->reservation();
        $r->setTableIds([7, 4]);
        $before = ReservationAuditSnapshot::of($r);

        $r->setTableIds([4, 7]);

        self::assertSame([], ReservationAuditSnapshot::diff($before, ReservationAuditSnapshot::of($r)));
    }

    public function testCombinedTablesSnapshotUsesTableIds(): void
    {
        $r = $this->reservation();
        $r->setTableIds([4, 5]);

        self::assertSame([4, 5], ReservationAuditSnapshot::of($r)['tables']);
    }
}
