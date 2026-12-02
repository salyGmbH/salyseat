<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Reservation;

use App\Module\Reservation\Application\Dto\ReservationDto;
use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Venue\Domain\Entity\Venue;
use PHPUnit\Framework\TestCase;

final class ReservationDtoPublicTest extends TestCase
{
    public function testPublicArrayContainsNoInternalFields(): void
    {
        $venue = new Venue(new Tenant('Test', 'test'), 'Saal', 'restaurant');
        $r = new Reservation(
            venue:      $venue,
            guestName:  'Max Mustermann',
            guestEmail: 'max@example.com',
            partySize:  4,
            startsAt:   new \DateTimeImmutable('2026-11-30 19:00:00'),
            endsAt:     new \DateTimeImmutable('2026-11-30 21:00:00'),
        );
        // Kein Setter vorhanden (Notizen werden über die ORM-Ebene befüllt) → per Reflection.
        $prop = new \ReflectionProperty(Reservation::class, 'adminNotes');
        $prop->setValue($r, 'Problem-Gast, bitte Vorkasse');

        $public = ReservationDto::fromEntity($r)->toPublicArray();

        foreach ([
            'admin_notes', 'guest_internal_notes', 'guest_blocked', 'guest_blocked_reason',
            'guest_no_show_count', 'guest_hinweise', 'guest_gasttypen', 'guest_id',
            'table_number', 'table_ids', 'checked_out_at', 'guest_email', 'guest_phone',
        ] as $internal) {
            self::assertArrayNotHasKey($internal, $public, "'$internal' darf nicht öffentlich sein");
        }

        self::assertStringNotContainsString('Problem-Gast', json_encode($public, JSON_THROW_ON_ERROR));

        // Was das Widget tatsächlich braucht (start.component.ts, Storno-/Bewertungsseiten):
        foreach (['id', 'token', 'venue_id', 'venue_name', 'guest_name', 'party_size', 'starts_at', 'ends_at', 'status', 'deposit_required'] as $needed) {
            self::assertArrayHasKey($needed, $public);
        }
    }
}
