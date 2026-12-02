<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Datev;

/**
 * Summe eines Mitarbeiters im Abrechnungsmonat — entspricht einer
 * Bewegungsdaten-Zeile im LODAS-Export.
 */
final class PayrollLine
{
    public function __construct(
        public readonly string $employeeId,
        public readonly string $employeeName,
        /** null = noch keine DATEV-Personalnummer hinterlegt (blockiert den Export) */
        public readonly ?string $personnelNumber,
        public readonly int $entryCount,
        public readonly int $grossMinutes,
        public readonly int $pauseMinutes,
        public readonly int $netMinutes,
        /** Zu buchende Lohnart (eigene oder Standard); null = keine hinterlegt (blockiert den Export) */
        public readonly ?string $lohnart = null,
        /** true = bewusst vom Export ausgenommen (z. B. festes Gehalt) — nur zur Info in der Vorschau */
        public readonly bool $excluded = false,
    ) {}

    /**
     * Netto-Stunden auf 2 Nachkommastellen, kaufmännisch gerundet. Es wird
     * bewusst erst die Minuten-SUMME umgerechnet und nicht jede Schicht einzeln
     * gerundet — sonst summieren sich Rundungsfehler über den Monat.
     */
    public function netHours(): float
    {
        return round($this->netMinutes / 60, 2);
    }
}
