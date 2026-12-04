<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Command\CreateReservation;

use App\Module\Tenant\Application\TenantEntitlements;
use App\Messenger\Message\PushReservationToPms;
use App\Messenger\Message\SendConfirmationEmail;
use App\Module\Availability\Application\AvailabilityService;
use App\Module\Reservation\Application\Service\TableOccupancy;
use App\Module\Reservation\Application\Service\VenueBookingLock;
use App\Module\Reservation\Domain\Entity\Guest;
use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Reservation\Domain\Repository\GuestRepositoryInterface;
use App\Module\Reservation\Domain\Service\BookingWindowValidator;
use App\Module\Reservation\Domain\Service\NoShowRiskScorer;
use App\Module\Reservation\Domain\Service\PreorderSelection;
use App\Module\Tenant\Application\Menu\PreorderMenuSource;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Venue\Domain\Entity\Venue;
use App\Shared\Phone\PhoneNumberNormalizer;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final class CreateReservationHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly GuestRepositoryInterface $guests,
        private readonly MessageBusInterface $bus,
        private readonly Connection $dbal,
        private readonly LoggerInterface $logger,
        private readonly NoShowRiskScorer $riskScorer,
        private readonly AvailabilityService $availability,
        private readonly BookingWindowValidator $bookingWindow,
        private readonly VenueBookingLock $venueLock,
        private readonly TableOccupancy $occupancy,
        private readonly TenantEntitlements $entitlements,
    ) {}

    public function __invoke(CreateReservationCommand $cmd): Reservation
    {
        $venue = $this->em->getRepository(Venue::class)->find($cmd->venueId)
            ?? throw new \DomainException('Venue nicht gefunden.');

        if (!$venue->isActive()) {
            throw new \DomainException('Dieses Venue nimmt aktuell keine Buchungen an.');
        }

        // Buchungsregeln serverseitig durchsetzen. Das Widget blendet unzulässige
        // Slots nur im Browser aus — ein direkter API-Aufruf konnte bisher
        // außerhalb der Öffnungszeiten, in der Vergangenheit oder mit beliebig
        // langer Dauer buchen (Tisch für Wochen blockiert). Die Dauer-Grenze gilt
        // für alle Aufrufer; Öffnungszeiten & Co. nicht für Admins (Walk-ins,
        // Sonderfälle — der Admin sieht die Konsequenzen im Tischplan).
        try {
            $this->bookingWindow->assertDurationSane($cmd->durationMinutes, $cmd->adminOverride);

            if (!$cmd->adminOverride) {
                $this->bookingWindow->assertGuestBookable(
                    startsAt:   $cmd->startsAt,
                    day:        $this->availability->getAvailability($venue, $cmd->startsAt->format('Y-m-d'), ''),
                    functional: $venue->getTenant()->getUiSettings()['widgetFunctional'] ?? [],
                    now:        new \DateTimeImmutable('now', $cmd->startsAt->getTimezone()),
                );
            }
        } catch (\DomainException $e) {
            $this->logger->warning('Reservierungsversuch außerhalb der Buchungsregeln abgelehnt', [
                'venue_id'         => $cmd->venueId,
                'starts_at'        => $cmd->startsAt->format(\DateTimeInterface::ATOM),
                'duration_minutes' => $cmd->durationMinutes,
                'source'           => $cmd->source,
                'reason'           => $e->getMessage(),
            ]);
            throw $e;
        }

        // Dauer vorab berechnen — wird sowohl für die Raumsperrungs-Prüfung
        // (volles Zeitfenster statt nur Startzeitpunkt) als auch weiter unten
        // für die eigentliche Reservierung gebraucht.
        $endsAt = $cmd->startsAt->modify(sprintf('+%d minutes', $cmd->durationMinutes ?? $venue->getEffectiveDefaultDurationMinutes()));

        // Raumsperrung prüfen — gegen das volle Zeitfenster [startsAt, endsAt),
        // nicht nur den Startzeitpunkt. Sonst würde eine Sperre wie 20:30–21:00
        // eine um 20:00 beginnende, bis 21:30 laufende Reservierung nicht
        // erkennen, obwohl sie in die Sperrzeit hineinragt.
        if ($this->occupancy->isVenueBlocked($venue->getId()->toRfc4122(), $cmd->startsAt, $endsAt)) {
            throw new \DomainException('Dieser Raum ist für das gewählte Datum gesperrt.');
        }

        $tenant = $venue->getTenant();

        // Telefonnummer einmalig normalisieren (E.164) — wird sowohl für den
        // neu angelegten Gast als auch für die Reservierung selbst verwendet,
        // damit beide Kopien konsistent im selben Format gespeichert werden
        // und die Telefonsuche im Admin zuverlässig matcht.
        $normalizedGuestPhone = ($cmd->guestPhone !== null && $cmd->guestPhone !== '')
            ? PhoneNumberNormalizer::normalize($cmd->guestPhone)
            : $cmd->guestPhone;

        $guest = $this->guests->findByTenantAndEmail($tenant->getId(), $cmd->guestEmail);

        if ($guest === null) {
            $guest = new Guest($tenant, $cmd->guestName, $cmd->guestEmail);
            if ($normalizedGuestPhone !== null) {
                $guest->setPhone($normalizedGuestPhone);
            }
        } elseif ($guest->getName() === '' && trim($cmd->guestName) !== '') {
            // Per CSV-Import nur mit E-Mail angelegter Gast: Name aus der ersten
            // Buchung übernehmen. Ein vorhandener Name wird nie überschrieben.
            $guest->setName(trim($cmd->guestName));
        }

        if ($this->isEffectivelyBlocked($guest, $tenant) && !$cmd->adminOverride) {
            $this->logger->warning('Reservierungsversuch von gesperrtem Gast abgelehnt', [
                'email'    => $cmd->guestEmail,
                'venue_id' => $cmd->venueId,
            ]);
            throw new \DomainException('Diese E-Mail-Adresse kann aktuell keine Reservierungen vornehmen.');
        }

        $reservation = new Reservation(
            $venue,
            $cmd->guestName,
            $cmd->guestEmail,
            $cmd->partySize,
            $cmd->startsAt,
            $endsAt,
            $normalizedGuestPhone,
            $cmd->guestNotes,
            $cmd->guestFirstName,
            $cmd->occasion,
            $cmd->kinderStuehle,
        );

        $this->applyDepositDecision($reservation, $tenant, $guest, $cmd->startsAt, $cmd->partySize);

        // ─── Race-Condition-Schutz ──────────────────────────────────────────────
        // Zwischen "ist der Tisch frei?" (Lesen) und dem tatsächlichen Speichern
        // lag bisher kein Schutz gegen parallele Requests: zwei gleichzeitige
        // Buchungen für denselben Tisch/Zeitraum konnten beide die Prüfung als
        // "frei" bestehen und beide gespeichert werden (Doppelbuchung). Ein
        // MySQL Named Lock pro Venue serialisiert alle Buchungsversuche für
        // dasselbe Venue, sodass Prüfung+Speichern je Request atomar wirkt —
        // ohne den dynamischen JSON-Tischplan in ein klassisches Row-Level-
        // Locking-Schema pressen zu müssen. Andere Venues sind von diesem Lock
        // nicht betroffen und können weiterhin parallel buchen.
        $venueId           = $venue->getId()->toRfc4122();
        $packageLockHeld   = false;
        $this->venueLock->lockVenue($venueId);

        try {
            // ─── Kinderstühle-Kapazität ─────────────────────────────────────────────
            // Die online konfigurierte Obergrenze (tenant.uiSettings.widgetFunctional.
            // kinderStuehleOnline) wurde bisher nur im Frontend als statischer Stepper-
            // Max-Wert verwendet — nie gegen bereits durch andere, zeitlich überlappende
            // Reservierungen verbrauchte Kinderstühle geprüft. Dadurch konnte für
            // dasselbe Zeitfenster beliebig oft die volle Anzahl "gleichzeitig" gebucht
            // werden. Prüfung läuft innerhalb des Venue-Locks (wie die Tischprüfungen
            // unten), damit zwei parallele Anfragen sich nicht gegenseitig überholen.
            if ($cmd->kinderStuehle > 0) {
                $uiSettings          = $tenant->getUiSettings() ?? [];
                $kinderStuehleOnline = (int) ($uiSettings['widgetFunctional']['kinderStuehleOnline'] ?? 0);

                if ($kinderStuehleOnline <= 0) {
                    throw new \DomainException('Kinderstühle sind für dieses Venue aktuell nicht buchbar.');
                }

                $bereitsGebucht = (int) $this->dbal->fetchOne(
                    'SELECT COALESCE(SUM(r.kinder_stuehle), 0)
                       FROM reservations r
                      WHERE r.venue_id  = UNHEX(REPLACE(?, \'-\', \'\'))
                        AND r.status    NOT IN (\'cancelled\', \'completed\', \'no_show\')
                        AND r.starts_at < ?
                        AND r.ends_at   > ?',
                    [$venue->getId()->toRfc4122(), $endsAt->format('Y-m-d H:i:s'), $cmd->startsAt->format('Y-m-d H:i:s')],
                );

                if ($bereitsGebucht + $cmd->kinderStuehle > $kinderStuehleOnline) {
                    $verbleibend = max(0, $kinderStuehleOnline - $bereitsGebucht);
                    $this->logger->warning('Reservierungsversuch: Kinderstühle-Limit überschritten', [
                        'venue_id'    => $cmd->venueId,
                        'angefragt'   => $cmd->kinderStuehle,
                        'verbleibend' => $verbleibend,
                        'starts_at'   => $cmd->startsAt->format(\DateTimeInterface::ATOM),
                    ]);
                    throw new \DomainException(
                        $verbleibend > 0
                            ? "Für diesen Zeitraum sind nur noch {$verbleibend} Kinderstuhl/Kinderstühle verfügbar."
                            : 'Für diesen Zeitraum sind aktuell keine Kinderstühle mehr verfügbar.'
                    );
                }
            }

            // ─── Automatische Tischzuweisung ──────────────────────────────────────
            // Nur im Widget-Flow (adminOverride=false): passendsten freien Tisch suchen.
            // Admin-Reservierungen ohne expliziten Tisch bleiben bewusst auf Warteliste —
            // der Admin weist den Tisch manuell zu.
            if ($cmd->tableNumber === null) {
                if (!$cmd->adminOverride) {
                    $uiSettings             = $tenant->getUiSettings() ?? [];
                    $ausstehendBestaetigung = $this->isAusstehendBestaetigungActive($uiSettings, $cmd->startsAt);

                    $tableNumbers = $this->findBestTable(
                        venueId:        $venue->getId()->toRfc4122(),
                        partySize:      $cmd->partySize,
                        startsAt:       $cmd->startsAt,
                        endsAt:         $endsAt,
                        tables:         $venue->getLayout()['tables'] ?? [],
                        venue:          $venue,
                        cleanupMinutes: $this->occupancy->cleanupMinutes($uiSettings),
                    );

                    if ($tableNumbers !== null) {
                        $reservation->setTableNumber($tableNumbers[0]);
                        // Mehrere Tische (automatisch kombiniert, siehe findBestTable):
                        // vollständige Liste zusätzlich in table_ids persistieren, damit
                        // ALLE beteiligten Tische korrekt als belegt gelten (Anzeige im
                        // Tischplan, künftige Verfügbarkeitsprüfung, Admin-Ansicht).
                        if (count($tableNumbers) > 1) {
                            $reservation->setTableIds($tableNumbers);
                        }
                        // Nur bestätigen wenn kein "ausstehende Bestätigung"-Modus aktiv ist.
                        if (!$ausstehendBestaetigung) {
                            $reservation->confirm();
                        }
                    }
                }
                // Kein Tisch / Admin ohne Tischauswahl → Reservierung bleibt pending (Warteliste)
            } else {
                // Prüfen ob der explizit gewählte Tisch gesperrt ist
                if ($this->occupancy->isTableBlocked($venue, $cmd->tableNumber, $cmd->startsAt, $endsAt)) {
                    $this->logger->warning('Reservierungsversuch auf gesperrtem Tisch abgelehnt', [
                        'venue_id'     => $cmd->venueId,
                        'table_number' => $cmd->tableNumber,
                        'starts_at'    => $cmd->startsAt->format(\DateTimeInterface::ATOM),
                        'email'        => $cmd->guestEmail,
                    ]);
                    throw new \DomainException('Dieser Tisch ist für das gewählte Datum gesperrt und kann nicht reserviert werden.');
                }

                // Kapazität prüfen — anders als bei der automatischen Zuweisung
                // (findBestTable(), die seats >= partySize immer beachtet) wurde
                // bei explizit gewählten Tischen bislang gar nicht geprüft, ob
                // der Tisch überhaupt genug Plätze für die Personenzahl hat.
                // Bei kombinierten Tischen (mehrere Tische gleichzeitig gewählt,
                // s. $cmd->tableIds unten) zählt die SUMME aller beteiligten
                // Tische, nicht nur der hier übergebene erste ($cmd->tableNumber).
                $comboTableNumbers = ($cmd->tableIds !== null && count($cmd->tableIds) > 1)
                    ? array_map('intval', $cmd->tableIds)
                    : [$cmd->tableNumber];
                $totalSeats = $this->totalSeatsForTables($venue, $comboTableNumbers);
                // Gast-Buchung mit unbekannter Tischnummer: früher wurde die Kapazitäts-
                // prüfung dann stillschweigend übersprungen (null) und eine Reservierung
                // auf einen nicht existierenden Tisch angelegt. Admins dürfen weiterhin
                // frei zuweisen (Layout kann sich gerade ändern).
                if ($totalSeats === null && !$cmd->adminOverride) {
                    $this->logger->warning('Reservierungsversuch auf unbekanntem Tisch abgelehnt', [
                        'venue_id'     => $cmd->venueId,
                        'table_number' => $cmd->tableNumber,
                        'email'        => $cmd->guestEmail,
                    ]);
                    throw new \DomainException('Der gewählte Tisch ist nicht verfügbar.');
                }
                // Bewusste Überbelegung durch das Personal (Zusatzstuhl): im Admin
                // nach Rückfrage erlaubt, im Widget nie. Bewusst vor der Ablehnung
                // unten und mit eigenem Log-Eintrag, damit im Support nachvollziehbar
                // bleibt, dass die Überbelegung gewollt war und kein Prüfungsfehler.
                $overCapacityAccepted = $totalSeats !== null
                    && $totalSeats < $cmd->partySize
                    && $cmd->adminOverride
                    && $cmd->allowOverCapacity;
                if ($overCapacityAccepted) {
                    $this->logger->info('Überbelegung eines Tisches vom Personal bestätigt', [
                        'venue_id'     => $cmd->venueId,
                        'table_number' => $cmd->tableNumber,
                        'table_ids'    => $comboTableNumbers,
                        'party_size'   => $cmd->partySize,
                        'total_seats'  => $totalSeats,
                    ]);
                }
                if ($totalSeats !== null && $totalSeats < $cmd->partySize && !$overCapacityAccepted) {
                    $this->logger->warning('Reservierungsversuch mit zu kleinem Tisch abgelehnt', [
                        'venue_id'     => $cmd->venueId,
                        'table_number' => $cmd->tableNumber,
                        'party_size'   => $cmd->partySize,
                        'total_seats'  => $totalSeats,
                        'email'        => $cmd->guestEmail,
                    ]);
                    throw new \DomainException('Der gewählte Tisch bietet nicht genug Plätze für die angegebene Personenzahl.');
                }

                // Zusätzlich gegen bestehende Reservierungen prüfen — isTableBlocked()
                // oben deckt nur manuelle Admin-Sperren ab, NICHT ob der Tisch bereits
                // durch eine andere Reservierung im selben Zeitraum belegt ist. Ohne
                // diese Prüfung konnte ein Gast einen längst gebuchten Tisch erneut
                // reservieren (z. B. über die Tischplan-Auswahl im Widget).
                $uiSettings     = $tenant->getUiSettings() ?? [];
                $cleanupMinutes = $this->occupancy->cleanupMinutes($uiSettings);
                $windowStart    = $cleanupMinutes > 0 ? $cmd->startsAt->modify("-{$cleanupMinutes} minutes") : $cmd->startsAt;
                $windowEnd      = $cleanupMinutes > 0 ? $endsAt->modify("+{$cleanupMinutes} minutes")       : $endsAt;
                $bookedSet      = $this->occupancy->bookedTableNumbers($venue->getId()->toRfc4122(), $windowStart, $windowEnd);

                if (isset($bookedSet[$cmd->tableNumber])) {
                    $this->logger->warning('Reservierungsversuch auf bereits belegtem Tisch abgelehnt', [
                        'venue_id'     => $cmd->venueId,
                        'table_number' => $cmd->tableNumber,
                        'starts_at'    => $cmd->startsAt->format(\DateTimeInterface::ATOM),
                        'email'        => $cmd->guestEmail,
                    ]);
                    throw new \DomainException('Dieser Tisch ist für den gewählten Zeitraum bereits belegt. Bitte wähle einen anderen Tisch oder eine andere Uhrzeit.');
                }

                $reservation->setTableNumber($cmd->tableNumber);

                // Explizit gewählter Tisch: direkt bestätigen, außer die "ausstehende
                // Bestätigung"-Regel (inkl. Tage-/Uhrzeiten-Eingrenzung) greift für
                // diesen Termin.
                $ausstehendBestaetigung = $this->isAusstehendBestaetigungActive($uiSettings, $cmd->startsAt);
                if (!$ausstehendBestaetigung) {
                    $reservation->confirm();
                }
            }

            // Mehrfach-Tischauswahl (zusammengelegte Tische) — unabhängig vom obigen
            // Zweig, da der Admin z.B. für eine große Personenzahl mehrere Tische
            // gleichzeitig auswählt. $cmd->tableNumber ist dabei bereits der erste
            // Tisch der Auswahl; hier wird die vollständige Liste persistiert.
            if ($cmd->tableIds !== null && count($cmd->tableIds) > 0) {
                $explicitTableIds = array_map('intval', $cmd->tableIds);

                // Belegungsstand separat ermitteln (nicht die $bookedSet-Variable aus
                // dem obigen tableNumber-Zweig wiederverwenden — die existiert nicht,
                // wenn dieser Zweig für die automatische Zuweisung durchlaufen wird).
                $tableIdsUiSettings = $tenant->getUiSettings() ?? [];
                $tableIdsCleanup    = $this->occupancy->cleanupMinutes($tableIdsUiSettings);
                $tableIdsWinStart   = $tableIdsCleanup > 0 ? $cmd->startsAt->modify("-{$tableIdsCleanup} minutes") : $cmd->startsAt;
                $tableIdsWinEnd     = $tableIdsCleanup > 0 ? $endsAt->modify("+{$tableIdsCleanup} minutes")       : $endsAt;
                $tableIdsBookedSet  = $this->occupancy->bookedTableNumbers($venue->getId()->toRfc4122(), $tableIdsWinStart, $tableIdsWinEnd);

                // Jeden weiteren Tisch der Auswahl ebenfalls gegen Sperrungen UND
                // bestehende Reservierungen prüfen (oben wird nur $cmd->tableNumber
                // geprüft — ohne diese Schleife könnte ein gesperrter oder bereits
                // gebuchter Zusatztisch unbemerkt mitreserviert werden).
                foreach ($explicitTableIds as $extraTableId) {
                    if ($this->occupancy->isTableBlocked($venue, $extraTableId, $cmd->startsAt, $endsAt)) {
                        $this->logger->warning('Reservierungsversuch auf gesperrtem Tisch (Mehrfachauswahl) abgelehnt', [
                            'venue_id'     => $cmd->venueId,
                            'table_number' => $extraTableId,
                            'starts_at'    => $cmd->startsAt->format(\DateTimeInterface::ATOM),
                            'email'        => $cmd->guestEmail,
                        ]);
                        throw new \DomainException('Einer der gewählten Tische ist für das gewählte Datum gesperrt und kann nicht reserviert werden.');
                    }
                    if (isset($tableIdsBookedSet[$extraTableId])) {
                        $this->logger->warning('Reservierungsversuch auf bereits belegtem Tisch (Mehrfachauswahl) abgelehnt', [
                            'venue_id'     => $cmd->venueId,
                            'table_number' => $extraTableId,
                            'starts_at'    => $cmd->startsAt->format(\DateTimeInterface::ATOM),
                            'email'        => $cmd->guestEmail,
                        ]);
                        throw new \DomainException('Einer der gewählten Tische ist für den gewählten Zeitraum bereits belegt. Bitte wähle eine andere Auswahl oder Uhrzeit.');
                    }
                }

                $reservation->setTableIds($explicitTableIds);
            }

            if ($cmd->source !== null) {
                $reservation->setSource($cmd->source);
            }

            if ($cmd->hotelRoomNumber !== null) {
                $reservation->setHotelRoomNumber($cmd->hotelRoomNumber);
            }

            if ($cmd->packages !== null && count($cmd->packages) > 0) {
                // Packages sind ein Add-on (im Plan Menü/Maître enthalten). Vor dem Package-Lock
                // prüfen, damit kein Lock gehalten wird, wenn die Buchung ohnehin scheitert.
                $this->entitlements->assertAddon($tenant, 'packages');

                // Package-Kontingente gelten pro Tenant über ALLE Venues. Der Venue-Lock
                // oben serialisiert nur ein Venue — zwei parallele Buchungen in zwei
                // Venues desselben Restaurants konnten das Kontingent beide "frei"
                // sehen und es gemeinsam überschreiten. Deshalb zusätzlich ein Lock pro
                // Tenant (immer NACH dem Venue-Lock, siehe VenueBookingLock).
                $this->venueLock->lockPackageQuota($tenant->getId()->toRfc4122());
                $packageLockHeld = true;

                $availablePackages = $tenant->getUiSettings()['packages'] ?? [];
                $totalQuantity     = 0;
                $bookingDate       = $cmd->startsAt->format('Y-m-d');

                foreach ($cmd->packages as $selection) {
                    $packageId = (string) ($selection['package_id'] ?? '');
                    $quantity  = (int) ($selection['quantity'] ?? 0);

                    if ($packageId === '' || $quantity < 1) {
                        throw new \DomainException('Ungültige Package-Auswahl.');
                    }

                    $package = null;
                    foreach ($availablePackages as $p) {
                        if (($p['id'] ?? null) === $packageId) {
                            $package = $p;
                            break;
                        }
                    }
                    if ($package === null || empty($package['active'])) {
                        throw new \DomainException('Das gewählte Package ist nicht verfügbar.');
                    }

                    // Gültigkeitszeitraum: das Package darf nur für Reservierungen gebucht
                    // werden, deren Datum innerhalb von validFrom/validTo liegt (beide optional).
                    $validFrom = $package['validFrom'] ?? null;
                    $validTo   = $package['validTo']   ?? null;
                    if ((!empty($validFrom) && $bookingDate < $validFrom)
                        || (!empty($validTo) && $bookingDate > $validTo)) {
                        throw new \DomainException('Das gewählte Package ist für dieses Datum nicht verfügbar.');
                    }

                    // Gesamtkontingent: Summe aller bisher nicht stornierten Buchungen dieses
                    // Packages (über alle Reservierungen hinweg, s. Package::totalQuantity)
                    // darf durch diese Buchung nicht überschritten werden.
                    $packageTotalQuantity = isset($package['totalQuantity']) && $package['totalQuantity'] !== null && $package['totalQuantity'] !== ''
                        ? (int) $package['totalQuantity']
                        : null;
                    if ($packageTotalQuantity !== null) {
                        // Nur Buchungen DIESES Tenants zählen: Package-IDs sind Freitext aus den
                        // Tenant-Einstellungen (bisher Zeitstempel) und nicht global eindeutig —
                        // ohne Tenant-Filter verbrauchte ein fremdes Restaurant mit gleicher ID
                        // das Kontingent.
                        $alreadySold = (int) $this->dbal->fetchOne(
                            'SELECT COALESCE(SUM(rp.quantity), 0)
                               FROM reservation_packages rp
                               INNER JOIN reservations r ON r.id = rp.reservation_id
                               INNER JOIN venues       v ON v.id = r.venue_id
                              WHERE rp.package_id = ?
                                AND v.tenant_id   = UNHEX(REPLACE(?, \'-\', \'\'))
                                AND r.status != \'cancelled\'',
                            [$packageId, $tenant->getId()->toRfc4122()],
                        );
                        if ($alreadySold + $quantity > $packageTotalQuantity) {
                            throw new \DomainException('Für das gewählte Package ist nicht mehr genug Kontingent verfügbar.');
                        }
                    }

                    $totalQuantity += $quantity;
                    if ($totalQuantity > $cmd->partySize) {
                        throw new \DomainException('Die Anzahl der gewählten Packages darf die Personenzahl nicht überschreiten.');
                    }

                    $reservation->addPackage(
                        $packageId,
                        $package['name'] ?? '',
                        isset($package['pricePerPerson']) ? (int) $package['pricePerPerson'] : null,
                        $quantity,
                    );
                }
            }

            if ($cmd->preorderItems !== null && count($cmd->preorderItems) > 0) {
                // Essenswünsche hängen an der digitalen Speisekarte (Add-on). Kein
                // eigenes Kontingent → kein zusätzlicher Lock nötig; gespeichert wird
                // im selben flush wie die Reservierung (atomar).
                $this->entitlements->assertAddon($tenant, 'speisekarte');
                // Quelle (Speisekarten-Editor oder eigene Gerichteliste/PDF-Import) entscheidet PreorderMenuSource.
                $sections = PreorderMenuSource::sections($tenant->getUiSettings() ?? []);
                foreach (PreorderSelection::normalize($cmd->preorderItems, $sections, $cmd->partySize) as $item) {
                    $reservation->addPreorderItem(
                        $item['dish_id'],
                        $item['dish_name'],
                        $item['section_title'],
                        $item['price'],
                        $item['quantity'],
                    );
                }
            }

            $reservation->setGuest($guest);
            $guest->incrementReservations();

            // Beide Entities in einem einzigen flush persistieren — atomar.
            // Würden wir zweimal save() aufrufen, hätten wir zwei Transaktionen:
            // Wenn die zweite schlägt, wäre der Gäste-Counter bereits hochgezählt.
            $this->em->persist($guest);
            $this->em->persist($reservation);
            $this->em->flush();
        } finally {
            // Locks in jedem Fall freigeben — auch bei einer DomainException
            // (z. B. gesperrter Tisch) weiter oben im try-Block.
            if ($packageLockHeld) {
                $this->venueLock->unlockPackageQuota($tenant->getId()->toRfc4122());
            }
            $this->venueLock->unlockVenue($venueId);
        }

        $this->logger->info('Reservierung erstellt', [
            'reservation_id' => $reservation->getId()->toRfc4122(),
            'venue_id'       => $cmd->venueId,
            'email'          => $cmd->guestEmail,
            'starts_at'      => $cmd->startsAt->format(\DateTimeInterface::ATOM),
            'party_size'     => $cmd->partySize,
            'table_number'   => $reservation->getTableNumber(),
        ]);

        $this->bus->dispatch(new SendConfirmationEmail(
            reservationId:    $reservation->getId()->toRfc4122(),
            guestEmail:       $cmd->guestEmail,
            guestName:        $cmd->guestName,
            reservationToken: $reservation->getToken(),
            startsAt:         $reservation->getStartsAt()->format('d.m.Y H:i'),
            partySize:        $cmd->partySize,
            venueName:        $venue->getName(),
            tenantId:         $tenant->getId()->toRfc4122(),
            guestFirstName:   $cmd->guestFirstName,
            occasion:         $cmd->occasion,
        ));

        $this->bus->dispatch(new PushReservationToPms(
            $reservation->getId()->toRfc4122(),
            $tenant->getId()->toRfc4122(),
        ));

        return $reservation;
    }

    /**
     * Summiert die Plätze der übergebenen Tischnummern anhand des
     * Tischplans (venue->getLayout()['tables']) — für die Kapazitätsprüfung
     * bei explizit gewählten Tischen (s. __invoke()). Gleiche Nummer-Auflösung
     * wie in findBestTable() ('id' bevorzugt, Fallback 'number').
     *
     * Liefert null, wenn eine der angefragten Tischnummern im Tischplan
     * nicht gefunden wird — die Kapazitätsprüfung wird dann übersprungen,
     * statt eine Reservierung wegen einer Dateninkonsistenz zu blockieren.
     *
     * @param list<int> $tableNumbers
     */
    private function totalSeatsForTables(Venue $venue, array $tableNumbers): ?int
    {
        $seatsByNumber = [];
        foreach ($venue->getLayout()['tables'] ?? [] as $t) {
            $num = isset($t['id'])     ? (int) $t['id']
                 : (isset($t['number']) ? (int) $t['number'] : null);
            if ($num === null) {
                continue;
            }
            $seatsByNumber[$num] = isset($t['seats']) ? (int) $t['seats'] : 0;
        }

        $total = 0;
        foreach ($tableNumbers as $num) {
            if (!isset($seatsByNumber[$num])) {
                return null;
            }
            $total += $seatsByNumber[$num];
        }

        return $total;
    }

    /**
     * Ein Gast gilt auch dann als gesperrt, wenn sein No-Show-Zähler den
     * aktuell konfigurierten Schwellenwert erreicht/überschreitet — auch wenn
     * das persistierte "blocked"-Flag (noch) nicht gesetzt ist, weil der
     * Schwellenwert erst nach dem letzten No-Show geändert wurde.
     */
    private function isEffectivelyBlocked(Guest $guest, Tenant $tenant): bool
    {
        if ($guest->isBlocked()) {
            return true;
        }

        $uiSettings = $tenant->getUiSettings() ?? [];
        $threshold  = isset($uiSettings['noShowAutoBlockThreshold'])
            ? (int) $uiSettings['noShowAutoBlockThreshold']
            : null;

        return $threshold !== null && $guest->getNoShowCount() >= $threshold;
    }

    /**
     * Entscheidet, ob für diese Reservierung eine No-Show-Kartenanzahlung
     * erforderlich ist, und hält das Ergebnis auf der Reservation fest.
     * Zwei Modi (tenant.uiSettings.widgetFunctional.noShowMode):
     *  - 'always' (Default, unverändertes Altverhalten): Anzahlung für JEDE
     *    Buchung, sobald noShowSchutzAktiv an ist — keine Risikoprüfung.
     *  - 'risk_based': NoShowRiskScorer entscheidet pro Buchung anhand von
     *    Gast-Historie, Vorlaufzeit und Personenzahl; nur bei Score über dem
     *    vom Tenant gewählten Schwellenwert wird eine Karte verlangt.
     * Bewusst außerhalb des Venue-Locks (hängt nicht von Tisch-/Kapazitäts-
     * daten ab) und vor dem Anlegen des Reservation-Datensatzes, damit der
     * Controller die Entscheidung direkt aus der zurückgegebenen Entity lesen
     * kann, ohne einen separaten Rückgabewert einzuführen.
     */
    private function applyDepositDecision(
        Reservation $reservation,
        Tenant $tenant,
        Guest $guest,
        \DateTimeImmutable $startsAt,
        int $partySize,
    ): void {
        $fn = $tenant->getUiSettings()['widgetFunctional'] ?? [];

        if (!($fn['noShowSchutzAktiv'] ?? false)) {
            return; // No-Show-Schutz komplett aus — nichts zu entscheiden
        }

        if (($fn['noShowMode'] ?? 'always') !== 'risk_based') {
            $reservation->setDepositRequired(true); // Altverhalten: immer
            return;
        }

        $threshold = (int) ($fn['noShowRiskThreshold'] ?? 50);
        $result    = $this->riskScorer->score($guest, $startsAt, $partySize, new \DateTimeImmutable());
        $required  = $result->exceeds($threshold);

        $reservation->setDepositRequired($required, $result->total);

        if ($required) {
            $this->logger->info('No-Show-Risiko-Score verlangt Kartenanzahlung', [
                'guest_email' => $guest->getEmail(),
                'score'       => $result->total,
                'threshold'   => $threshold,
                'breakdown'   => $result->breakdown,
            ]);
        }
    }

    /**
     * Prüft, ob für diesen konkreten Termin die "ausstehende Bestätigung"
     * greifen soll. Berücksichtigt neben dem Haupt-Schalter auch die im
     * Widget-Einstellungen-UI konfigurierte Eingrenzung auf bestimmte Tage
     * (ausstehendScope/ausstehendDaten) und optional Uhrzeitfenster
     * (ausstehendUhrzeitAktiv/ausstehendUhrzeiten) — vorher wurde hier immer
     * nur der globale ausstehendBestaetigung-Schalter gelesen, wodurch die
     * feineren Einstellungen aus dem Admin-UI faktisch wirkungslos waren.
     */
    private function isAusstehendBestaetigungActive(array $uiSettings, \DateTimeImmutable $startsAt): bool
    {
        $functional = $uiSettings['widgetFunctional'] ?? [];

        if (!($functional['ausstehendBestaetigung'] ?? false)) {
            return false;
        }

        $scope = $functional['ausstehendScope'] ?? 'immer';
        if ($scope !== 'tage') {
            return true;
        }

        $dateStr = $startsAt->format('Y-m-d');
        $daten   = $functional['ausstehendDaten'] ?? [];
        if (!in_array($dateStr, $daten, true)) {
            return false;
        }

        if (!($functional['ausstehendUhrzeitAktiv'] ?? false)) {
            return true;
        }

        $timeStr = $startsAt->format('H:i');
        foreach (($functional['ausstehendUhrzeiten'] ?? []) as $fenster) {
            $von = $fenster['von'] ?? null;
            $bis = $fenster['bis'] ?? null;
            if ($von !== null && $bis !== null && $timeStr >= $von && $timeStr < $bis) {
                return true;
            }
        }

        return false;
    }

    /**
     * Findet die beste verfügbare Tisch-Zuweisung für die Personenzahl im
     * Zeitfenster [$startsAt, $endsAt). Passt kein einzelner Tisch, wird
     * automatisch eine Kombination mehrerer im Tischplan als "kombinierbar"
     * markierter Tische gesucht (siehe findBestCombination) — vorher wurde
     * die Reservierung in diesem Fall einfach auf "wartend" gesetzt, obwohl
     * z. B. zwei benachbarte 4er-Tische zusammen locker für 8 Personen
     * gereicht hätten.
     *
     * @param array<int, array<string, mixed>> $tables  Aus venue->getLayout()['tables']
     * @return list<int>|null  Liste der zugewiesenen Tischnummern (1 Eintrag = Einzeltisch)
     */
    private function findBestTable(
        string $venueId,
        int $partySize,
        \DateTimeImmutable $startsAt,
        \DateTimeImmutable $endsAt,
        array $tables,
        Venue $venue,
        int $cleanupMinutes = 0,
    ): ?array {
        if (empty($tables)) {
            return null;
        }

        // Clean-up-Zeit symmetrisch auf beide Seiten des gesuchten Fensters anwenden —
        // das hält automatisch den gewünschten Puffer zu JEDER Nachbar-Reservierung
        // ein, egal ob sie davor oder danach liegt. cleanupMinutes=0 (Schalter aus)
        // ergibt exakt die bisherige Abfrage ohne Puffer.
        $windowStart = $cleanupMinutes > 0 ? $startsAt->modify("-{$cleanupMinutes} minutes") : $startsAt;
        $windowEnd   = $cleanupMinutes > 0 ? $endsAt->modify("+{$cleanupMinutes} minutes")   : $endsAt;

        $bookedSet = $this->occupancy->bookedTableNumbers($venueId, $windowStart, $windowEnd);

        // Alle verfügbaren Tische (unabhängig von der Kapazität — auch kleine
        // Tische werden gebraucht, um Kombinationen zu bilden) mit Kapazität
        // und ggf. konfigurierten Kombinationspartnern sammeln.
        $available = [];
        foreach ($tables as $t) {
            // Frontend speichert Tische mit Key 'id' (PlacedTable.id).
            // Fallback auf 'number' für Rückwärtskompatibilität.
            $num   = isset($t['id'])     ? (int) $t['id']
                   : (isset($t['number']) ? (int) $t['number'] : null);
            $seats = isset($t['seats']) ? (int) $t['seats'] : 0;

            if ($num === null || $seats <= 0) {
                continue;
            }
            if (isset($bookedSet[$num])) {
                continue;
            }
            if ($this->occupancy->isTableBlocked($venue, $num, $startsAt, $endsAt)) {
                continue;
            }

            $combinableWith = [];
            if (isset($t['combinableWith']) && is_array($t['combinableWith'])) {
                $combinableWith = array_values(array_unique(array_map('intval', $t['combinableWith'])));
            }

            $available[$num] = ['number' => $num, 'seats' => $seats, 'combinableWith' => $combinableWith];
        }

        if (empty($available)) {
            return null;
        }

        // 1) Einzelner Tisch, der allein reicht: kleinste ausreichende Kapazität
        //    (minimiert "Verschwendung").
        $singleCandidates = array_values(array_filter($available, static fn ($t) => $t['seats'] >= $partySize));
        if (!empty($singleCandidates)) {
            usort($singleCandidates, static fn ($a, $b) => $a['seats'] - $b['seats']);
            return [$singleCandidates[0]['number']];
        }

        // 2) Kein einzelner Tisch reicht aus: automatisch eine Kombination
        //    aus im Tischplan als "kombinierbar" markierten Nachbartischen suchen.
        return $this->findBestCombination($available, $partySize);
    }

    /**
     * Sucht unter den freien Tischen die beste zusammenhängende Kombination
     * (verknüpft über `combinableWith`, im Tischplan-Editor vom Admin einmalig
     * konfiguriert), deren Plätze zusammen für $partySize reichen.
     *
     * "Beste" heißt: möglichst wenig "Verschwendung" (kleinste ausreichende
     * Gesamtkapazität), bei Gleichstand die wenigsten Tische. Es werden NUR
     * Tische kombiniert, die der Admin explizit als nebeneinanderstehend /
     * kombinierbar markiert hat — nie beliebige freie Tische im selben Raum,
     * da die sonst quer im Restaurant verteilt sein könnten.
     *
     * @param array<int, array{number:int, seats:int, combinableWith:list<int>}> $available  Indiziert nach Tischnummer
     * @return list<int>|null
     */
    private function findBestCombination(array $available, int $partySize): ?array
    {
        // Gruppengröße bewusst begrenzt: in der Praxis werden selten mehr als
        // 3-4 Tische für eine Reservierung zusammengelegt; die Begrenzung
        // hält die Suche (Backtracking über die combinableWith-Graphen) auch
        // bei größeren Tischplänen performant.
        $maxGroupSize = 5;
        $best = null; // ['ids' => list<int>, 'totalSeats' => int]

        foreach ($available as $start) {
            $this->searchCombination(
                [$start['number']],
                $start['seats'],
                $available,
                $partySize,
                $maxGroupSize,
                $best,
            );
        }

        return $best !== null ? $best['ids'] : null;
    }

    /**
     * Backtracking-Suche über den combinableWith-Graphen: erweitert die
     * aktuell gewählte Tisch-Gruppe um Nachbarn JEDES bereits gewählten
     * Tisches (nicht nur des zuletzt hinzugefügten) — so werden auch
     * sternförmige Anordnungen erkannt, bei denen z. B. zwei Tische beide
     * neben einem dritten stehen, aber nicht direkt miteinander verknüpft
     * sind. Sobald die Gruppe groß genug ist, wird nicht weiter vergrößert
     * (mehr Tische als nötig würden nur unnötig weitere Tische blockieren).
     *
     * @param list<int> $chosenIds
     * @param array<int, array{number:int, seats:int, combinableWith:list<int>}> $available
     * @param array{ids:list<int>, totalSeats:int}|null $best
     */
    private function searchCombination(
        array $chosenIds,
        int $totalSeats,
        array $available,
        int $partySize,
        int $maxGroupSize,
        ?array &$best,
    ): void {
        if ($totalSeats >= $partySize) {
            if ($best === null
                || $totalSeats < $best['totalSeats']
                || ($totalSeats === $best['totalSeats'] && count($chosenIds) < count($best['ids']))
            ) {
                $best = ['ids' => $chosenIds, 'totalSeats' => $totalSeats];
            }
            return;
        }

        if (count($chosenIds) >= $maxGroupSize) {
            return;
        }

        $frontier = [];
        foreach ($chosenIds as $id) {
            foreach ($available[$id]['combinableWith'] ?? [] as $neighborId) {
                if (isset($available[$neighborId]) && !in_array($neighborId, $chosenIds, true)) {
                    $frontier[$neighborId] = true;
                }
            }
        }

        foreach (array_keys($frontier) as $nextId) {
            $this->searchCombination(
                [...$chosenIds, $nextId],
                $totalSeats + $available[$nextId]['seats'],
                $available,
                $partySize,
                $maxGroupSize,
                $best,
            );
        }
    }
}
