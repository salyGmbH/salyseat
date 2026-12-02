<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Command\UpdateReservation;

use App\Module\Reservation\Application\Service\ReservationSlotGuard;
use App\Module\Reservation\Application\Service\VenueBookingLock;
use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Reservation\Domain\Repository\ReservationRepositoryInterface;
use App\Module\Venue\Domain\Entity\Venue;
use App\Shared\Phone\PhoneNumberNormalizer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

final class UpdateReservationHandler
{
    public function __construct(
        private readonly ReservationRepositoryInterface $reservations,
        private readonly EntityManagerInterface $em,
        private readonly VenueBookingLock $venueLock,
        private readonly ReservationSlotGuard $slotGuard,
    ) {}

    public function __invoke(UpdateReservationCommand $cmd): Reservation
    {
        $reservation = $this->reservations->findById(Uuid::fromString($cmd->reservationId))
            ?? throw new \DomainException('Reservierung nicht gefunden.');

        if ($reservation->getVenue()->getTenant()->getId()->toRfc4122() !== $cmd->tenantId) {
            throw new \DomainException('Reservierung nicht gefunden.');
        }

        $newVenue = null;
        if ($cmd->venueId !== null) {
            $newVenue = $this->em->getRepository(Venue::class)->find($cmd->venueId)
                ?? throw new \DomainException('Ziel-Venue nicht gefunden.');
            if ($newVenue->getTenant()->getId()->toRfc4122() !== $cmd->tenantId) {
                throw new \DomainException('Ziel-Venue nicht gefunden.');
            }
        }

        $targetVenue = $newVenue ?? $reservation->getVenue();

        // Gleicher Lock wie beim Anlegen (reservation_create:<venueId>): zwischen
        // "Tisch frei?" und Speichern darf keine parallele Buchung dazwischenkommen.
        // Gesperrt wird das ZIEL-Venue — dort wird die Belegung geprüft.
        $venueId = $targetVenue->getId()->toRfc4122();
        $this->venueLock->lockVenue($venueId);

        try {
            $endsAt = null;
            if ($cmd->startsAt !== null) {
                $minutes = $cmd->durationMinutes ?? $reservation->getVenue()->getEffectiveDefaultDurationMinutes();
                $endsAt  = $cmd->startsAt->modify(sprintf('+%d minutes', $minutes));
            }

            $movesVenue = $newVenue !== null
                && !$newVenue->getId()->equals($reservation->getVenue()->getId());

            $this->assertNoDoubleBooking($reservation, $cmd, $targetVenue, $movesVenue, $endsAt);

            // Nur normalisieren, wenn tatsächlich ein neuer Wert übergeben wurde —
            // null bedeutet "unverändert lassen", '' bedeutet "Telefonnummer
            // löschen" (siehe Reservation::updateDetails()); beide Sonderfälle
            // dürfen von der Normalisierung nicht verändert werden.
            $normalizedGuestPhone = ($cmd->guestPhone !== null && $cmd->guestPhone !== '')
                ? PhoneNumberNormalizer::normalize($cmd->guestPhone)
                : $cmd->guestPhone;

            // Venue ZUERST: moveToVenue() verwirft die Tischzuweisung des alten Raums;
            // ein im selben Request mitgeschickter neuer Tisch wird danach gesetzt.
            if ($movesVenue) {
                $reservation->moveToVenue($newVenue);
            }

            $reservation->updateDetails(
                guestName:  $cmd->guestName,
                partySize:  $cmd->partySize,
                startsAt:   $cmd->startsAt,
                endsAt:     $endsAt,
                guestPhone: $normalizedGuestPhone,
                guestNotes: $cmd->guestNotes,
                guestFirstName: $cmd->guestFirstName,
                occasion:       $cmd->occasion,
            );

            if ($cmd->tableNumber !== false) {
                $reservation->setTableNumber(is_int($cmd->tableNumber) ? $cmd->tableNumber : null);
            }

            if ($cmd->tableIds !== false) {
                $reservation->setTableIds(is_array($cmd->tableIds) ? array_map('intval', $cmd->tableIds) : null);
            }

            $this->reservations->save($reservation);
        } finally {
            $this->venueLock->unlockVenue($venueId);
        }

        return $reservation;
    }

    /**
     * Prüft den ZIELZUSTAND (neue Zeit / neuer Tisch / neuer Raum) gegen Belegung und
     * Sperren. Nur wenn sich etwas Belegungsrelevantes ändert — ein reines Ändern von
     * Name oder Notiz darf nicht an einer schon bestehenden Überschneidung scheitern.
     */
    private function assertNoDoubleBooking(
        Reservation $reservation,
        UpdateReservationCommand $cmd,
        Venue $targetVenue,
        bool $movesVenue,
        ?\DateTimeImmutable $newEndsAt,
    ): void {
        $occupancyChanges = $cmd->startsAt !== null
            || $cmd->tableNumber !== false
            || $cmd->tableIds !== false
            || $movesVenue;

        if (!$occupancyChanges || !in_array($reservation->getStatus(), ReservationSlotGuard::OCCUPYING_STATUSES, true)) {
            return;
        }

        // Nach einem Raumwechsel gilt die alte Zuweisung nicht mehr (siehe moveToVenue()).
        $tableNumber = $cmd->tableNumber !== false ? $cmd->tableNumber : ($movesVenue ? null : $reservation->getTableNumber());
        $tableIds    = $cmd->tableIds    !== false ? $cmd->tableIds    : ($movesVenue ? null : $reservation->getTableIds());

        $this->slotGuard->assertFree(
            $targetVenue,
            $this->slotGuard->resolve($tableNumber, $tableIds),
            $cmd->startsAt ?? $reservation->getStartsAt(),
            $newEndsAt     ?? $reservation->getEndsAt(),
            $reservation->getId()->toRfc4122(),
        );
    }
}
