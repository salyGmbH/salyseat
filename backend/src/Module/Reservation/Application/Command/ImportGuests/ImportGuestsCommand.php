<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Command\ImportGuests;

final class ImportGuestsCommand
{
    /**
     * @param list<list<string>> $rows    Datenzeilen ohne Kopfzeile (aus GuestCsvReader)
     * @param array<int, string> $mapping Spaltenindex → Feld, bereits geprüft (GuestImportColumns::sanitize)
     * @param bool $dryRun           true = nur prüfen und zählen, nichts speichern (Vorschau)
     * @param bool $marketingConsent Nutzer bestätigt, dass für die Liste Werbe-Einwilligungen vorliegen
     */
    public function __construct(
        public readonly string $tenantId,
        public readonly array $rows,
        public readonly array $mapping,
        public readonly bool $dryRun,
        public readonly bool $marketingConsent,
    ) {}
}
