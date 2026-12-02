<?php

declare(strict_types=1);

namespace App\Module\Shift\Infrastructure\Datev;

use App\Module\Shift\Domain\Datev\PayrollExport;
use App\Module\Shift\Domain\Datev\DatevExportSettings;

/**
 * Schreibt Bewegungsdaten im ASCII-Importformat von DATEV LODAS
 * (Mandanten → Datenübernahme → ASCII-Import).
 *
 * Aufbau laut LODAS-Schnittstellenhandbuch:
 *   [Allgemein]         Ziel, Berater-/Mandantennummer, Trennzeichen/Formate
 *   [Satzbeschreibung]  Satzart 1 = u_lod_bwd_buchung_standard (Standardbuchung)
 *   [Bewegungsdaten]    je Mitarbeiter eine Zeile: Abrechnungszeitraum; Stunden;
 *                       Bearbeitungsschlüssel; Lohnart (Standard oder je
 *                       Mitarbeiter abweichend); Personalnummer
 *
 * Bearbeitungsschlüssel 1 = Stundenbuchung (der Stundenlohn selbst kommt aus
 * den Personalstammdaten in LODAS, NICHT aus dieser Datei).
 * Zeichensatz ANSI (Windows-1252), Zeilenende CR/LF — beides von LODAS verlangt.
 *
 * Bewusst KEIN "Lohn und Gehalt"-Format: dort gibt es kein festes Standard-
 * format, das Importprofil legt jedes Lohnbüro selbst an.
 */
final class DatevLodasFileWriter
{
    /** Bearbeitungsschlüssel für Stundenbuchungen. */
    private const BS_STUNDEN = '1';

    /** @throws \DomainException wenn der Export Blocker hat — darf nie still geschrieben werden */
    public function write(PayrollExport $export, DatevExportSettings $settings): string
    {
        if (!$export->isExportable() || !$settings->hasCompleteHeader()) {
            throw new \DomainException('Der DATEV-Export ist noch nicht vollständig — bitte die angezeigten Hinweise beheben.');
        }

        $period = $export->period->start()->format('d.m.Y');

        $rows = [
            '[Allgemein]',
            'Ziel=LODAS',
            'Version_SST=1.0',
            'BeraterNr=' . $settings->getBeraterNr(),
            'MandantenNr=' . $settings->getMandantenNr(),
            'Feldtrennzeichen=;',
            'Zahlenkomma=,',
            'Datumsformat=TT.MM.JJJJ',
            '',
            '[Satzbeschreibung]',
            '1;u_lod_bwd_buchung_standard;abrechnung_zeitraum#bwd;bs_wert_butab#bwd;bs_nr#bwd;la_eigene#bwd;pnr#bwd;',
            '',
            '[Bewegungsdaten]',
        ];

        // Ausgenommene Mitarbeiter (z. B. festes Gehalt) gehören nie in die Datei.
        foreach ($export->exportedLines() as $line) {
            if ($line->personnelNumber === null || $line->lohnart === null) {
                // Durch isExportable() eigentlich ausgeschlossen — doppelt abgesichert,
                // weil eine unvollständige Zeile den ganzen Import scheitern lässt.
                throw new \DomainException(sprintf('DATEV-Personalnummer oder Lohnart fehlt für %s.', $line->employeeName));
            }

            $rows[] = implode(';', [
                '1',
                $period,
                number_format($line->netHours(), 2, ',', ''),
                self::BS_STUNDEN,
                $line->lohnart,
                $line->personnelNumber,
            ]) . ';';
        }

        $content = implode("\r\n", $rows) . "\r\n";

        // Die Datei enthält nur Ziffern und ASCII-Schlüssel — die Umwandlung ist
        // Absicherung für den Fall, dass später Textfelder (z. B. Namen) dazukommen.
        return mb_convert_encoding($content, 'Windows-1252', 'UTF-8');
    }

    public function fileName(PayrollExport $export, DatevExportSettings $settings): string
    {
        return sprintf('DATEV_LODAS_%s_%s.txt', $settings->getMandantenNr() ?? 'mandant', $export->period->toString());
    }
}
