<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Command\ConfirmReservation;

use App\Module\Reservation\Application\Service\ReservationSlotGuard;
use App\Module\Reservation\Application\Service\VenueBookingLock;
use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Reservation\Domain\Entity\ReservationStatus;
use App\Module\Reservation\Domain\Repository\ReservationRepositoryInterface;
use Symfony\Component\Uid\Uuid;

final class ConfirmReservationHandler
{
    public function __construct(
        private readonly ReservationRepositoryInterface $reservations,
        private readonly VenueBookingLock $venueLock,
        private readonly ReservationSlotGuard $slotGuard,
    ) {}

    public function __invoke(ConfirmReservationCommand $cmd): Reservation
    {
        $reservation = $this->findForTenant($cmd->reservationId, $cmd->tenantId);

        if ($reservation->isCancelled()) {
            throw new \DomainException('Eine stornierte Reservierung kann nicht bestätigt werden.');
        }

        // Ein normales "Bestätigen" (pending → confirmed) belegt nichts Neues. Wird
        // aber eine bereits beendete Reservierung (completed / no_show) wieder
        // aktiviert — so öffnet das Admin-Frontend sie mit Tisch —, kann der Tisch
        // in der Zwischenzeit anderweitig vergeben worden sein.
        $reactivates = in_array($reservation->getStatus(), [ReservationStatus::COMPLETED, ReservationStatus::NO_SHOW], true);
        if (!$reactivates) {
            $reservation->confirm();
            $this->reservations->save($reservation);

            return $reservation;
        }

        $venueId = $reservation->getVenue()->getId()->toRfc4122();
        $this->venueLock->lockVenue($venueId);
        try {
            $this->slotGuard->assertFree(
                $reservation->getVenue(),
                $this->slotGuard->tablesOf($reservation),
                $reservation->getStartsAt(),
                $reservation->getEndsAt(),
                $reservation->getId()->toRfc4122(),
            );

            $reservation->confirm();
            $this->reservations->save($reservation);
        } finally {
            $this->venueLock->unlockVenue($venueId);
        }

        return $reservation;
    }

    private function findForTenant(string $reservationId, string $tenantId): Reservation
    {
        $reservation = $this->reservations->findById(Uuid::fromString($reservationId))
            ?? throw new \DomainException('Reservierung nicht gefunden.');

        // Tenant-Prüfung: verhindert, dass ein Admin die Daten eines anderen Tenants manipuliert
        if ($reservation->getVenue()->getTenant()->getId()->toRfc4122() !== $tenantId) {
            throw new \DomainException('Reservierung nicht gefunden.');
        }

        return $reservation;
    }
}
