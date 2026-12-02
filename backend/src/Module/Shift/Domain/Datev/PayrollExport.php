<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Datev;

/**
 * Ergebnis der Monatsaufbereitung: die Zeilen für DATEV plus alles, was der
 * Admin vor dem Download wissen muss.
 *
 *  - blockers: der Export darf NICHT erzeugt werden (z. B. fehlende Personal-
 *    nummer, noch offene Schicht). Eine Datei mit Lücken würde in der Lohn-
 *    abrechnung still falsche Beträge erzeugen.
 *  - warnings: Export ist möglich, aber auffällig (z. B. unplausibel lange
 *    Schicht durch vergessenes Auschecken) — der Admin soll bewusst entscheiden.
 */
final class PayrollExport
{
    /**
     * @param list<PayrollLine> $lines
     * @param list<string>      $blockers
     * @param list<string>      $warnings
     */
    public function __construct(
        public readonly PayrollPeriod $period,
        public readonly array $lines,
        public readonly array $blockers,
        public readonly array $warnings,
    ) {}

    public function isExportable(): bool
    {
        return $this->blockers === [];
    }

    /**
     * Nur die Zeilen, die tatsächlich in die Datei gehen (ohne ausgenommene Mitarbeiter).
     *
     * @return list<PayrollLine>
     */
    public function exportedLines(): array
    {
        return array_values(array_filter($this->lines, static fn (PayrollLine $l): bool => !$l->excluded));
    }

    /** Summe der exportierten Netto-Minuten (ausgenommene Mitarbeiter zählen nicht). */
    public function totalNetMinutes(): int
    {
        return array_sum(array_map(static fn (PayrollLine $l): int => $l->netMinutes, $this->exportedLines()));
    }
}
