<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Datev;

use App\Module\Shift\Domain\Entity\TimeClockEntry;

/**
 * Verdichtet die Stempelzeiten eines Monats zu einer Netto-Stundensumme je
 * Mitarbeiter und prüft, ob das Ergebnis gefahrlos an DATEV übergeben werden kann.
 * Reine Domainlogik ohne I/O — die Einträge lädt der Application-Handler.
 *
 * Fachliche Regeln:
 *  - Zuordnung zum Monat über den CHECK-IN-Zeitpunkt. Eine Nachtschicht vom
 *    31.08. 22:00 bis 01.09. 03:00 zählt komplett zum August — so wie sie auch in
 *    der Zeiterfassungs-Auswertung erscheint. Eine Aufteilung an der Monatsgrenze
 *    würde dieselbe Schicht auf zwei Abrechnungen verteilen.
 *  - Abgerechnet wird die Netto-Zeit (abzüglich gestempelter Pausen), s.
 *    TimeClockEntry::netWorkedMinutes().
 *  - Noch offene Einträge blockieren den Export, statt still weggelassen zu
 *    werden: sonst fehlen Stunden in der Lohnabrechnung, ohne dass es jemand merkt.
 *  - Vom Export ausgenommene Mitarbeiter (z. B. festes Gehalt) erscheinen nur zur
 *    Info in der Vorschau; für sie gelten keine Sperren (Personalnummer, Lohnart,
 *    offene Schicht) und keine Plausibilitätswarnungen.
 */
final class PayrollAggregator
{
    /** Ab dieser Netto-Dauer ist eine einzelne Schicht auffällig (§3 ArbZG: max. 10 Std./Tag). */
    private const PLAUSIBLE_MAX_NET_MINUTES = 600;

    /**
     * @param iterable<TimeClockEntry> $entries       Einträge mit Check-in im Monat (bereits tenant-gefiltert!)
     * @param array<string, string>    $employeeNames employeeId => Name (alle Mitarbeiter des Tenants, auch inaktive)
     */
    public function aggregate(
        PayrollPeriod $period,
        DatevExportSettings $settings,
        iterable $entries,
        array $employeeNames,
        \DateTimeImmutable $now,
    ): PayrollExport {
        $blockers = [];
        $warnings = [];

        if (!$settings->hasCompleteHeader()) {
            $blockers[] = 'Bitte zuerst Beraternummer und Mandantennummer hinterlegen (vom Steuerberater bzw. Lohnbüro).';
        }

        $start = $period->start();
        $end   = $period->endExclusive();

        /** @var array<string, array{count: int, gross: int, pause: int, net: int}> $sums */
        $sums         = [];
        $openNames    = [];
        $longShifts   = [];
        $unreviewed   = [];

        foreach ($entries as $entry) {
            // Defensiv: der Aufrufer filtert schon, aber ein falscher Monat darf
            // hier nie mitgerechnet werden.
            if ($entry->getClockInAt() < $start || $entry->getClockInAt() >= $end) {
                continue;
            }

            $employeeId = $entry->getEmployeeId();
            $name       = $employeeNames[$employeeId] ?? 'Unbekannter Mitarbeiter';
            $net        = $entry->netWorkedMinutes();
            $excluded   = $settings->isExcluded($employeeId);

            if ($net === null) {
                if (!$excluded) {
                    $openNames[$employeeId] = $name;
                }
                continue;
            }

            // Automatisch beendet und noch nicht geprüft: die Zeit ist eine Annahme
            // (geplantes Ende bzw. Höchstdauer) — exportierbar, aber deutlich markiert.
            if (!$excluded && $entry->needsReview()) {
                $unreviewed[] = sprintf('%s am %s', $name, $entry->getClockInAt()->format('d.m.Y'));
            }

            $clockOut = $entry->getClockOutAt();
            \assert($clockOut !== null);
            $gross = (int) round(($clockOut->getTimestamp() - $entry->getClockInAt()->getTimestamp()) / 60);

            $sum = $sums[$employeeId] ?? ['count' => 0, 'gross' => 0, 'pause' => 0, 'net' => 0];
            $sums[$employeeId] = [
                'count' => $sum['count'] + 1,
                'gross' => $sum['gross'] + $gross,
                'pause' => $sum['pause'] + max(0, $gross - $net),
                'net'   => $sum['net'] + $net,
            ];

            if (!$excluded && $net > self::PLAUSIBLE_MAX_NET_MINUTES) {
                $longShifts[] = sprintf(
                    '%s am %s (%s Std.)',
                    $name,
                    $entry->getClockInAt()->format('d.m.Y'),
                    number_format($net / 60, 2, ',', ''),
                );
            }
        }

        if ($openNames !== []) {
            $blockers[] = sprintf(
                'Noch nicht ausgecheckt: %s. Bitte zuerst auschecken, sonst fehlen diese Stunden in der Abrechnung.',
                implode(', ', array_values($openNames)),
            );
        }

        $lines = [];
        foreach ($sums as $employeeId => $sum) {
            // Eine Zeile mit 0 Stunden hat in LODAS keinen Nutzen — weglassen.
            if ($sum['net'] <= 0) {
                continue;
            }

            $employeeId = (string) $employeeId;
            $name       = $employeeNames[$employeeId] ?? 'Unbekannter Mitarbeiter';
            $lines[]    = new PayrollLine(
                $employeeId, $name, $settings->personnelNumberFor($employeeId),
                $sum['count'], $sum['gross'], $sum['pause'], $sum['net'],
                $settings->lohnartFor($employeeId),
                $settings->isExcluded($employeeId),
            );
        }

        usort($lines, static fn (PayrollLine $a, PayrollLine $b): int => strcasecmp($a->employeeName, $b->employeeName));

        $exported       = array_values(array_filter($lines, static fn (PayrollLine $l): bool => !$l->excluded));
        $missingNumbers = array_map(
            static fn (PayrollLine $l): string => $l->employeeName,
            array_values(array_filter($exported, static fn (PayrollLine $l): bool => $l->personnelNumber === null)),
        );
        $missingLohnart = array_map(
            static fn (PayrollLine $l): string => $l->employeeName,
            array_values(array_filter($exported, static fn (PayrollLine $l): bool => $l->lohnart === null)),
        );

        if ($missingNumbers !== []) {
            $blockers[] = sprintf('DATEV-Personalnummer fehlt für: %s.', implode(', ', $missingNumbers));
        }

        if ($missingLohnart !== []) {
            $blockers[] = sprintf(
                'Lohnart fehlt für: %s. Bitte eine Standard-Lohnart oder eine eigene Lohnart je Mitarbeiter hinterlegen.',
                implode(', ', $missingLohnart),
            );
        }

        if ($exported === [] && $openNames === []) {
            $blockers[] = $lines === []
                ? 'Im gewählten Monat gibt es keine abgeschlossenen Arbeitszeiten.'
                : 'Alle Mitarbeiter mit Arbeitszeiten in diesem Monat sind vom Export ausgenommen.';
        }

        if (!$period->isClosedAt($now)) {
            $warnings[] = 'Der Monat ist noch nicht abgeschlossen — später erfasste Zeiten fehlen in dieser Datei.';
        }

        if ($longShifts !== []) {
            $warnings[] = sprintf(
                'Ungewöhnlich lange Schichten (über 10 Std. netto, evtl. vergessenes Auschecken): %s.',
                implode('; ', $longShifts),
            );
        }

        if ($unreviewed !== []) {
            $warnings[] = sprintf(
                'Automatisch beendet und noch nicht geprüft (vergessenes Ausstempeln): %s. Bitte in der Zeiterfassung bestätigen oder korrigieren.',
                implode('; ', $unreviewed),
            );
        }

        return new PayrollExport($period, $lines, $blockers, $warnings);
    }
}
