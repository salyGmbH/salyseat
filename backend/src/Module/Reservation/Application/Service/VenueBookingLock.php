<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Service;

use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;

/**
 * MySQL Named Locks für buchungskritische Schreibpfade.
 *
 * Alle Pfade, die Tische, Zeitfenster oder Kontingente einer Reservierung
 * verändern (Anlegen, Verschieben/Bearbeiten, Wieder-Öffnen), müssen zwischen
 * "Ist frei?" und "Speichern" denselben Lock halten — sonst entsteht wieder eine
 * Lücke für Doppelbuchungen. Deshalb hier zentral statt pro Handler kopiert.
 *
 * Reihenfolge bei mehreren Locks: IMMER erst Venue, dann Package-Kontingent
 * (verhindert Deadlocks).
 *
 * Grenze: Named Locks sind an die DB-Connection gebunden und gelten nicht
 * clusterübergreifend (Replicas/Proxy ohne Sticky-Connections) — siehe CLAUDE.md.
 */
final class VenueBookingLock
{
    private const TIMEOUT_SECONDS = 10;

    public function __construct(
        private readonly Connection $dbal,
        private readonly LoggerInterface $logger,
    ) {}

    /** Serialisiert alle Buchungs-/Änderungsvorgänge eines Venues (Namensraum wie bisher: reservation_create:<venueId>). */
    public function lockVenue(string $venueId): void
    {
        $this->acquire('reservation_create:' . $venueId, ['venue_id' => $venueId]);
    }

    public function unlockVenue(string $venueId): void
    {
        $this->release('reservation_create:' . $venueId);
    }

    /**
     * Package-Kontingente gelten pro TENANT über alle Venues hinweg. Der Venue-Lock
     * allein reicht deshalb nicht: zwei Buchungen in verschiedenen Venues desselben
     * Restaurants konnten beide die Kontingentprüfung bestehen.
     */
    public function lockPackageQuota(string $tenantId): void
    {
        $this->acquire('package_quota:' . $tenantId, ['tenant_id' => $tenantId]);
    }

    public function unlockPackageQuota(string $tenantId): void
    {
        $this->release('package_quota:' . $tenantId);
    }

    /** @param array<string, string> $context */
    private function acquire(string $name, array $context): void
    {
        if ((int) $this->dbal->fetchOne('SELECT GET_LOCK(?, ?)', [$name, self::TIMEOUT_SECONDS]) !== 1) {
            $this->logger->error('Konnte Buchungs-Lock nicht erhalten (Timeout)', $context + ['lock' => $name]);

            throw new \DomainException('Der Buchungsvorgang ist gerade stark ausgelastet. Bitte versuche es in einem Moment erneut.');
        }
    }

    private function release(string $name): void
    {
        $this->dbal->executeStatement('SELECT RELEASE_LOCK(?)', [$name]);
    }
}
