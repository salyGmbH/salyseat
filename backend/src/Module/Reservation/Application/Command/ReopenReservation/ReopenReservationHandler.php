<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Command\ReopenReservation;

use App\Module\Reservation\Application\Service\ReservationSlotGuard;
use App\Module\Reservation\Application\Service\VenueBookingLock;
use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Reservation\Domain\Entity\ReservationStatus;
use App\Module\Reservation\Domain\Repository\ReservationRepositoryInterface;
use Symfony\Component\Uid\Uuid;

final class ReopenReservationHandler
{
    /** Nur beendete Reservierungen lassen sich wieder öffnen. */
    private const REOPENABLE = [
        ReservationStatus::CANCELLED,
        ReservationStatus::COMPLETED,
        ReservationStatus::NO_SHOW,
    ];

    public function __construct(
        private readonly ReservationRepositoryInterface $reservations,
        private readonly VenueBookingLock $venueLock,
        private readonly ReservationSlotGuard $slotGuard,
    ) {}

    public function __invoke(ReopenReservationCommand $cmd): Reservation
    {
        $reservation = $this->reservations->findById(Uuid::fromString($cmd->reservationId))
            ?? throw new \DomainException('Reservierung nicht gefunden.');

        if ($reservation->getVenue()->getTenant()->getId()->toRfc4122() !== $cmd->tenantId) {
            throw new \DomainException('Reservierung nicht gefunden.');
        }

        // Vorher setzte reopen() jeden Status zurück auf "pending" — auch eine gerade
        // sitzende oder bestätigte Reservierung (z. B. bei veraltetem Admin-Fenster).
        if (!in_array($reservation->getStatus(), self::REOPENABLE, true)) {
            throw new \DomainException('Diese Reservierung ist bereits aktiv.');
        }

        $venueId = $reservation->getVenue()->getId()->toRfc4122();
        $this->venueLock->lockVenue($venueId);
        try {
            // Der Tisch kann inzwischen anderweitig vergeben worden sein (z. B. nach
            // einer Stornierung). Ohne Prüfung entstand hier eine Doppelbuchung.
            $this->slotGuard->assertFree(
                $reservation->getVenue(),
                $this->slotGuard->tablesOf($reservation),
                $reservation->getStartsAt(),
                $reservation->getEndsAt(),
                $reservation->getId()->toRfc4122(),
            );

            // Eine irrtümliche No-Show-Markierung zählt sonst weiter gegen den Gast
            // (Auto-Sperre ab Schwellenwert).
            if ($reservation->getStatus() === ReservationStatus::NO_SHOW) {
                $reservation->getGuest()?->decrementNoShows();
            }

            $reservation->reopen();
            $this->reservations->save($reservation);
        } finally {
            $this->venueLock->unlockVenue($venueId);
        }

        return $reservation;
    }
}
