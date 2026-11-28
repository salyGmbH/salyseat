<?php

declare(strict_types=1);

namespace App\Shared\Phone;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Normalisiert frei eingegebene Telefonnummern (Gast-Formular im Widget,
 * Reservierungsformular im Admin, Kunden-Bearbeiten im Admin) auf ein
 * einheitliches Format (E.164, z. B. "+491701234567"), bevor sie gespeichert
 * werden.
 *
 * Ohne Normalisierung landet dieselbe Nummer je nach Eingabegewohnheit
 * ("0170 123456", "+49 170 123456", "0049 170 123456", ...) mehrfach
 * unterschiedlich in der Datenbank — das erschwert Deduplizierung und macht
 * die Telefonsuche (Gast-Autocomplete) unzuverlässig.
 *
 * Kann die Eingabe nicht eindeutig als Telefonnummer geparst werden (Tippfehler,
 * unvollständige Nummer, o.ä.), wird der getrimmte Rohwert unverändert
 * übernommen statt die Reservierung/den Gast abzulehnen — es gehen dadurch nie
 * Daten verloren, nur weil eine Nummer nicht exakt dem erwarteten Format
 * entspricht.
 */
final class PhoneNumberNormalizer
{
    /** Standard-Ländervorwahl für Nummern ohne führendes "+" (z. B. "0170..."). */
    private const DEFAULT_REGION = 'DE';

    public static function normalize(?string $raw, string $defaultRegion = self::DEFAULT_REGION): ?string
    {
        $trimmed = $raw !== null ? trim($raw) : '';
        if ($trimmed === '') {
            return null;
        }

        if (!class_exists(PhoneNumberUtil::class)) {
            // Dependency (giggsey/libphonenumber-for-php) fehlt/ist nicht installiert —
            // Rohwert unverändert übernehmen statt Widget/Admin mit einem 500er
            // abstürzen zu lassen, nur weil eine Nummer angegeben wurde.
            return $trimmed;
        }

        try {
            $util = PhoneNumberUtil::getInstance();
            $parsed = $util->parse($trimmed, $defaultRegion);
        } catch (NumberParseException) {
            // Kein gültig geparstes Nummernformat (z. B. Tippfehler) —
            // Rohwert unverändert übernehmen statt Daten zu verwerfen.
            return $trimmed;
        }

        if (!$util->isValidNumber($parsed)) {
            return $trimmed;
        }

        return $util->format($parsed, PhoneNumberFormat::E164);
    }
}