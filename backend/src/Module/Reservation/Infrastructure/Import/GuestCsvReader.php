<?php

declare(strict_types=1);

namespace App\Module\Reservation\Infrastructure\Import;

/**
 * Liest eine CSV-Datei (Gäste-Import) robust gegen das, was Excel & Co. erzeugen:
 *  - Kodierung: UTF-8 (mit/ohne BOM) oder Windows-1252 (Excel "CSV (Trennzeichen-getrennt)"
 *    unter deutschem Windows) — sonst würde aus "Müller" ein "MÃ¼ller".
 *  - Trennzeichen: ; , Tab oder | — erkannt an der Kopfzeile (deutsches Excel nimmt ;,
 *    Exporte aus OpenTable/resmio meist ,).
 *  - Zeilenumbrüche \r\n / \n / \r, Felder in Anführungszeichen mit Umbrüchen darin.
 *
 * Reine Funktion ohne Seiteneffekte — Grenzen (Größe/Zeilen) prüft der Aufrufer
 * zusätzlich, hier wird nur hart abgebrochen, damit eine riesige Datei nicht den
 * Speicher sprengt.
 */
final class GuestCsvReader
{
    public const MAX_BYTES   = 5 * 1024 * 1024;
    public const MAX_ROWS    = 10_000;
    public const MAX_COLUMNS = 50;

    /**
     * @return array{headers: list<string>, rows: list<list<string>>, delimiter: string}
     * @throws \DomainException bei leerer/zu großer/unlesbarer Datei
     */
    public static function read(string $bytes): array
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new \DomainException('Die Datei ist zu groß (maximal 5 MB).');
        }

        $text = self::toUtf8($bytes);
        if (trim($text) === '') {
            throw new \DomainException('Die Datei ist leer.');
        }

        $delimiter = self::detectDelimiter($text);

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('Temporärer Speicher nicht verfügbar.');
        }
        fwrite($stream, $text);
        rewind($stream);

        $headers = null;
        $rows    = [];
        try {
            // escape '' — Backslashes in Notizen sind normaler Text, kein Escape-Zeichen
            while (($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
                // Komplett leere Zeilen (z. B. am Dateiende) überspringen
                if ($cells === [null] || implode('', array_map('strval', $cells)) === '') {
                    if ($headers !== null) {
                        $rows[] = [];   // Zeilennummern für Fehlermeldungen stabil halten
                    }
                    continue;
                }
                $cells = array_map(static fn ($c) => trim((string) $c), $cells);

                if ($headers === null) {
                    if (count($cells) > self::MAX_COLUMNS) {
                        throw new \DomainException(sprintf('Die Datei hat zu viele Spalten (maximal %d).', self::MAX_COLUMNS));
                    }
                    $headers = $cells;
                    continue;
                }

                if (count($rows) >= self::MAX_ROWS) {
                    throw new \DomainException(sprintf('Die Datei hat zu viele Zeilen (maximal %s Gäste pro Import). Bitte aufteilen.', number_format(self::MAX_ROWS, 0, ',', '.')));
                }
                $rows[] = array_slice($cells, 0, count($headers));
            }
        } finally {
            fclose($stream);
        }

        if ($headers === null) {
            throw new \DomainException('Die Datei enthält keine Kopfzeile.');
        }

        // Leere Zeilen am Ende abschneiden (Excel hängt gern welche an)
        while ($rows !== [] && end($rows) === []) {
            array_pop($rows);
        }

        return ['headers' => $headers, 'rows' => $rows, 'delimiter' => $delimiter];
    }

    private static function toUtf8(string $bytes): string
    {
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }
        if (str_starts_with($bytes, "\xFF\xFE") || str_starts_with($bytes, "\xFE\xFF")) {
            // "Unicode-Text" aus Excel (UTF-16)
            $converted = mb_convert_encoding(substr($bytes, 2), 'UTF-8', str_starts_with($bytes, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
            return is_string($converted) ? $converted : '';
        }
        if (mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }
        $converted = mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        return is_string($converted) ? $converted : '';
    }

    /** Trennzeichen, das in der ersten Zeile (außerhalb von Anführungszeichen) am häufigsten vorkommt. */
    private static function detectDelimiter(string $text): string
    {
        $firstLine = strtok($text, "\r\n") ?: '';
        $outside   = preg_replace('/"[^"]*"/', '', $firstLine) ?? $firstLine;

        $best = ';';
        $max  = 0;
        foreach ([';', ',', "\t", '|'] as $candidate) {
            $n = substr_count($outside, $candidate);
            if ($n > $max) {
                $max  = $n;
                $best = $candidate;
            }
        }
        return $best;
    }
}
