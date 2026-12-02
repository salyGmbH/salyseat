<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Service;

use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Reservation\Domain\Exception\TableUnavailableException;
use App\Module\Venue\Domain\Entity\Venue;

/**
 * Stellt sicher, dass eine bestehende Reservierung, die verschoben, umgesetzt
 * oder wieder aktiviert wird, keine Doppelbelegung erzeugt. Beim ANLEGEN
 * übernimmt das CreateReservationHandler; Bearbeiten und Wieder-Öffnen liefen
 * bisher komplett ohne Prüfung.
 *
 * Aufruf nur innerhalb von {@see VenueBookingLock::lockVenue()}.
 */
final class ReservationSlotGuard
{
    /** Status, in denen eine Reservierung einen Tisch belegt. */
    public const OCCUPYING_STATUSES = ['pending', 'confirmed', 'seated', 'cleanup'];

    public function __construct(
        private readonly TableOccupancy $occupancy,
    ) {}

    /**
     * Tische einer Reservierung — table_ids hat Vorrang vor table_number (wie in der
     * Belegungsprüfung).
     *
     * @return list<int>
     */
    public function tablesOf(Reservation $reservation): array
    {
        return $this->resolve($reservation->getTableNumber(), $reservation->getTableIds());
    }

    /**
     * @param list<int|string>|null $tableIds
     *
     * @return list<int>
     */
    public function resolve(?int $tableNumber, ?array $tableIds): array
    {
        if ($tableIds !== null && count($tableIds) > 0) {
            return array_values(array_unique(array_map('intval', $tableIds)));
        }

        return $tableNumber !== null ? [$tableNumber] : [];
    }

    /**
     * @param list<int> $tableNumbers
     *
     * @throws TableUnavailableException
     */
    public function assertFree(
        Venue $venue,
        array $tableNumbers,
        \DateTimeImmutable $startsAt,
        \DateTimeImmutable $endsAt,
        ?string $excludeReservationId,
    ): void {
        // Reservierung ohne Tisch (Warteliste) belegt nichts.
        if ($tableNumbers === []) {
            return;
        }

        $venueId = $venue->getId()->toRfc4122();

        if ($this->occupancy->isVenueBlocked($venueId, $startsAt, $endsAt)) {
            throw new TableUnavailableException('Der Raum ist für diesen Zeitraum gesperrt.');
        }

        foreach ($tableNumbers as $table) {
            if ($this->occupancy->isTableBlocked($venue, $table, $startsAt, $endsAt)) {
                throw new TableUnavailableException(sprintf('Tisch #%d ist für diesen Zeitraum gesperrt.', $table));
            }
        }

        $cleanup = $this->occupancy->cleanupMinutes($venue->getTenant()->getUiSettings() ?? []);
        $booked  = $this->occupancy->bookedTableNumbers(
            $venueId,
            $cleanup > 0 ? $startsAt->modify("-{$cleanup} minutes") : $startsAt,
            $cleanup > 0 ? $endsAt->modify("+{$cleanup} minutes")   : $endsAt,
            $excludeReservationId,
        );

        $conflicts = array_values(array_filter($tableNumbers, static fn (int $t): bool => isset($booked[$t])));
        if ($conflicts !== []) {
            throw new TableUnavailableException(sprintf(
                count($conflicts) === 1
                    ? 'Tisch #%s ist im gewählten Zeitraum bereits belegt.'
                    : 'Die Tische #%s sind im gewählten Zeitraum bereits belegt.',
                implode(', #', $conflicts),
            ));
        }
    }
}
