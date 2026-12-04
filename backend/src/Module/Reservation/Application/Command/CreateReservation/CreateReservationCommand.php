<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Command\CreateReservation;

final readonly class CreateReservationCommand
{
    public function __construct(
        public string $venueId,
        public string $guestName,
        public string $guestEmail,
        public int $partySize,
        public \DateTimeImmutable $startsAt,
        public ?string $guestPhone = null,
        public ?string $guestNotes = null,
        public ?string $guestFirstName = null,
        public ?string $occasion = null,
        public ?int $tableNumber = null,
        /** Mehrfach-Tischauswahl (zusammengelegte Tische) — null/leer = nur $tableNumber. */
        public ?array $tableIds = null,
        public ?int $durationMinutes = null,
        public bool $adminOverride = false,
        public ?string $source = null,
        public ?string $hotelRoomNumber = null,
        /**
         * Package-Auswahl mit Menge — wird serverseitig gegen
         * tenant.uiSettings.packages validiert (Existenz, aktiv, Summe <= partySize).
         *
         * @var array<int, array{package_id: string, quantity: int}>|null
         */
        public ?array $packages = null,
        /** Anzahl gewünschter Kinderstühle — wird serverseitig gegen das online konfigurierte Limit geprüft. */
        public int $kinderStuehle = 0,
        /**
         * Unverbindliche Essenswünsche aus dem Widget — werden serverseitig gegen
         * die aktuelle Speisekarte validiert (PreorderSelection).
         *
         * @var array<int, array{dish_id: string, quantity: int}>|null
         */
        public ?array $preorderItems = null,
        /**
         * Vom Personal bewusst bestätigte Überbelegung (z. B. Zusatzstuhl: 6 Personen
         * an einem 5er-Tisch). Wirkt NUR zusammen mit $adminOverride — ein Gast über
         * das Widget kann einen Tisch nie überbelegen, auch wenn das Flag gesetzt wäre.
         */
        public bool $allowOverCapacity = false,
    ) {}
}
