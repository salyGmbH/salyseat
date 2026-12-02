<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Service;

use App\Module\Availability\Infrastructure\Persistence\DoctrineTableBlockRepository;
use App\Module\Venue\Domain\Entity\Venue;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * Belegungs- und Sperrprüfungen für Tische/Räume — eine gemeinsame Quelle für
 * Anlegen, Bearbeiten und Wieder-Öffnen einer Reservierung, damit alle Pfade
 * dieselben Regeln anwenden. Muss innerhalb von {@see VenueBookingLock}
 * aufgerufen werden, wenn das Ergebnis danach gespeichert wird.
 */
final class TableOccupancy
{
    public function __construct(
        private readonly Connection $dbal,
        private readonly DoctrineTableBlockRepository $tableBlockRepo,
        private readonly LoggerInterface $logger,
    ) {}

    /** Clean-up-Puffer in Minuten — 0, wenn der Schalter in den Tenant-Settings aus ist. */
    public function cleanupMinutes(array $uiSettings): int
    {
        $timing = $uiSettings['reservationTiming'] ?? [];
        if (empty($timing['cleanupEnabled'])) {
            return 0;
        }

        return (int) ($timing['cleanupMinutes'] ?? 0);
    }

    /**
     * Ist der Raum im Fenster [startsAt, endsAt) gesperrt? Volles Zeitfenster statt
     * nur Startzeitpunkt: eine Sperre 20:30–21:00 trifft auch eine um 20:00
     * beginnende Reservierung.
     */
    public function isVenueBlocked(string $venueId, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): bool
    {
        $dateStr    = $startsAt->format('Y-m-d');
        $timeStr    = $startsAt->format('H:i');
        $endTimeStr = $endsAt->format('Y-m-d') === $dateStr ? $endsAt->format('H:i') : '24:00';

        return $this->dbal->fetchOne(
            'SELECT id FROM venue_blocks
              WHERE venue_id = UNHEX(REPLACE(?, \'-\', \'\'))
                AND date_from <= ? AND date_to >= ?
                AND (full_day = 1 OR (time_from < ? AND time_to > ?))
              LIMIT 1',
            [$venueId, $dateStr, $dateStr, $endTimeStr, $timeStr],
        ) !== false;
    }

    public function isTableBlocked(Venue $venue, int $tableNumber, \DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): bool
    {
        foreach ($this->tableBlockRepo->findByVenueAndTable($venue, $tableNumber) as $block) {
            // Volles Zeitfenster prüfen (nicht nur den Startzeitpunkt) — sonst
            // würde eine Sperre, die erst nach Reservierungsbeginn anfängt, aber
            // noch während der Reservierung läuft, übersehen.
            if ($block->overlaps($startsAt, $endsAt)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tischnummern, die im Fenster belegt sind (Schlüssel = Tischnummer).
     *
     * Eine Reservierung im Status "cleanup" (früh ausgecheckt) belegt den Tisch
     * nur bis zum echten Check-out (checked_out_at), nicht bis zum ursprünglich
     * geplanten Ende — wie im Admin-Tischplan. Sonst ließe sich ein Tisch, der
     * längst frei ist, weder per Admin noch online neu vergeben.
     *
     * @param string|null $excludeReservationId eigene Reservierung beim Bearbeiten ausnehmen
     *
     * @return array<int, true>
     */
    public function bookedTableNumbers(
        string $venueId,
        \DateTimeImmutable $windowStart,
        \DateTimeImmutable $windowEnd,
        ?string $excludeReservationId = null,
    ): array {
        $params = [
            'venueId'  => $venueId,
            'startsAt' => $windowStart->format('Y-m-d H:i:s'),
            'endsAt'   => $windowEnd->format('Y-m-d H:i:s'),
        ];
        $exclude = '';
        if ($excludeReservationId !== null) {
            $exclude = ' AND r.id <> UNHEX(REPLACE(:excludeId, \'-\', \'\'))';
            $params['excludeId'] = $excludeReservationId;
        }

        $rows = $this->dbal->fetchAllAssociative(
            'SELECT r.table_number AS tableNumber, r.table_ids AS tableIds
               FROM reservations r
              WHERE r.venue_id    = UNHEX(REPLACE(:venueId, \'-\', \'\'))
                AND r.status      NOT IN (\'cancelled\', \'completed\', \'no_show\')
                AND r.starts_at   < :endsAt
                AND (CASE WHEN r.status = \'cleanup\' AND r.checked_out_at IS NOT NULL
                          THEN LEAST(r.ends_at, r.checked_out_at)
                          ELSE r.ends_at END) > :startsAt' . $exclude,
            $params,
        );

        $booked = [];
        foreach ($rows as $row) {
            foreach ($this->resolveTableNumbers($row['tableNumber'], $row['tableIds']) as $num) {
                $booked[$num] = true;
            }
        }

        return $booked;
    }

    /** @return list<int> */
    private function resolveTableNumbers(mixed $tableNumber, mixed $tableIdsJson): array
    {
        $tableIds = [];
        if ($tableIdsJson !== null && $tableIdsJson !== '') {
            $decoded = json_decode((string) $tableIdsJson, true);
            if (is_array($decoded) && count($decoded) > 0) {
                $tableIds = array_values(array_unique(array_map('intval', $decoded)));
            } elseif (json_last_error() !== JSON_ERROR_NONE) {
                // Kaputtes table_ids-JSON würde sonst still auf nur table_number
                // zurückfallen — die übrigen tatsächlich belegten Kombi-Tische
                // gälten dann fälschlich als frei (Doppelbuchungsrisiko).
                $this->logger->error('Ungültiges table_ids-JSON beim Auflösen belegter Tische', [
                    'table_ids_raw' => (string) $tableIdsJson,
                    'json_error'    => json_last_error_msg(),
                ]);
            }
        }
        if (count($tableIds) > 0) {
            return $tableIds;
        }

        return ($tableNumber !== null && $tableNumber !== '') ? [(int) $tableNumber] : [];
    }
}
