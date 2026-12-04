<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Compliance;

/**
 * Minijob-Verdienstgrenze (Geringfügigkeitsgrenze, §8 Abs. 1a SGB IV).
 *
 * Seit 10/2022 dynamisch: Mindestlohn × 130 / 3, auf volle Euro aufgerundet.
 * Statt die Grenze selbst zu pflegen, pflegen wir nur den Mindestlohn je Jahr —
 * die Grenze folgt daraus (2024: 538 €, 2025: 556 €, 2026: 603 €, 2027: 633 €).
 * Für Jahre nach dem letzten bekannten Wert gilt der letzte Wert weiter: dann
 * warnt die Prüfung eher zu früh als zu spät, und es fällt beim nächsten
 * Mindestlohn-Beschluss hier auf.
 *
 * Geprüft wird pro Kalendermonat. Rechtlich zählt der Jahresdurchschnitt
 * (gelegentliches, unvorhersehbares Überschreiten in bis zu 2 Monaten ist
 * erlaubt) — für die Planung ist der Monat trotzdem die richtige Warnschwelle.
 */
final class MinijobLimit
{
    /** Gesetzlicher Mindestlohn in Cent pro Stunde, gültig ab 1.1. des Jahres. */
    private const MINIMUM_WAGE_CENTS = [
        2024 => 1241,
        2025 => 1282,
        2026 => 1390,
        2027 => 1460,
    ];

    public static function minimumWageCents(int $year): int
    {
        $cents = self::MINIMUM_WAGE_CENTS[array_key_first(self::MINIMUM_WAGE_CENTS)];
        foreach (self::MINIMUM_WAGE_CENTS as $fromYear => $value) {
            if ($fromYear <= $year) {
                $cents = $value;
            }
        }

        return $cents;
    }

    /** Monatliche Grenze in Cent (volle Euro). */
    public static function monthlyLimitCents(int $year): int
    {
        $euros = (int) ceil(self::minimumWageCents($year) * 130 / 3 / 100);

        return $euros * 100;
    }
}
