<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Command\ImportGuests;

/** Geprüfte Daten einer Importzeile (s. GuestImportRowParser). */
final class GuestImportRow
{
    /**
     * @param list<string> $gasttypen Keys aus den Tenant-Einstellungen
     * @param list<string> $hinweise  Keys aus den Tenant-Einstellungen
     * @param bool|null    $marketingConsent null = keine Angabe in der Zeile
     * @param list<string> $warnings  Felder, die nicht übernommen wurden
     */
    public function __construct(
        public readonly string $email,
        public readonly string $name,
        public readonly ?string $phone,
        public readonly ?\DateTimeImmutable $birthday,
        public readonly ?\DateTimeImmutable $weddingDate,
        public readonly ?string $allergies,
        public readonly ?string $internalNotes,
        public readonly array $gasttypen,
        public readonly array $hinweise,
        public readonly ?bool $marketingConsent,
        public readonly array $warnings,
    ) {}
}
