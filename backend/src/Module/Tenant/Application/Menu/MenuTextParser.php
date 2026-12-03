<?php

declare(strict_types=1);

namespace App\Module\Tenant\Application\Menu;

/**
 * Erkennt Rubriken, Gerichte und Preise in ausgelesenem Speisekarten-Text
 * (aus pdftotext oder OCR). Reine Regel-Logik ohne KI — deshalb ein VORSCHLAG,
 * den der Inhaber prüft. Allergene werden nicht erkannt.
 *
 * Regeln (Zeile für Zeile):
 *  - Zeile endet mit Preis ("… 18,90", "18,90 €", "€ 7.50", "12,-")  → Gericht; bei mehreren Preisen
 *    (klein/groß) zählt der LETZTE — davor stehende Mengen ("0,3l", OCR liest oft "0,31") stören so nicht
 *  - Zeile ist nur ein Preis                                         → Preis des vorigen Gerichts ohne Preis,
 *                                                                      sonst wird die Zeile darüber zum Gericht
 *  - kurze Zeile ohne Preis, GROSS geschrieben oder bekannte Rubrik  → neue Rubrik
 *  - sonstige Zeile direkt nach einem Gericht                         → Beschreibung (max. 2 Zeilen)
 *  - Getränke-Rubriken (Getränke, Weine, Bier …) werden übersprungen — Essenswünsche sind für Speisen
 *  - Kontaktdaten, Öffnungszeiten, Zusatzstoff-Legende werden ignoriert
 */
final class MenuTextParser
{
    private const DEFAULT_SECTION = 'Speisen';

    /** Platzhalter, wenn Preis + Beschreibung erkannt wurden, der Name aber nicht (OCR). */
    public const UNKNOWN_NAME = 'Gericht (Name nicht erkannt)';

    /** Rubrik-Stichwörter (auch ohne Großschreibung als Rubrik erkannt). */
    private const SECTION_WORDS = [
        'vorspeise', 'vorspeisen', 'suppe', 'suppen', 'salat', 'salate', 'hauptgericht', 'hauptgerichte',
        'hauptspeise', 'hauptspeisen', 'pasta', 'pizza', 'pizzen', 'fisch', 'fleisch', 'dessert', 'desserts',
        'nachspeise', 'nachspeisen', 'nachtisch', 'beilage', 'beilagen', 'kinder', 'kinderkarte', 'vegetarisch',
        'vegan', 'snacks', 'kleinigkeiten', 'antipasti', 'primi', 'secondi', 'dolci', 'burger', 'steaks',
        'spezialitäten', 'tagesgerichte', 'mittagstisch', 'frühstück', 'starters', 'mains', 'sides',
    ];

    /** Rubriken, deren Inhalt keine Speisen sind. */
    private const DRINK_WORDS = [
        'getränke', 'getraenke', 'wein', 'weine', 'weinkarte', 'bier', 'biere', 'spirituosen', 'softdrinks',
        'alkoholfrei', 'heißgetränke', 'heissgetränke', 'kaffee', 'tee', 'drinks', 'cocktails', 'longdrinks',
        'aperitif', 'aperitifs', 'digestif', 'digestifs', 'schnäpse', 'säfte', 'limonaden', 'beverages',
    ];

    /** Ein Preis ("7,90", "7.90", "12,-") mit optionaler Währung davor/danach. */
    private const PRICE = '(?:€\s*)?\d{1,3}(?:[.,]\d{2}|,-)(?:\s*(?:€|eur|euro))?';

    /** Ein oder mehrere Preise am Zeilenende (klein/groß, getrennt durch Leerzeichen, / oder |). */
    private const PRICE_TAIL = '/(?:^|\s)' . self::PRICE . '(?:\s*[\/|]?\s*' . self::PRICE . ')*\s*$/iu';

    /** Ganzzahliger Preis nur mit Währung ("20 €"), sonst wären "Tisch 12" o. Ä. Preise. */
    private const PRICE_TAIL_INT = '/(?:^|\s)(?:€\s*(?<p1>\d{1,3})|(?<p2>\d{1,3})\s*(?:€|eur|euro))\s*$/iu';

    /** Bis zu so vielen Zeilen Beschreibung pro Gericht. */
    private const MAX_DESC_LINES = 4;

    /**
     * @return list<array{title: string, dishes: list<array{name: string, description: string, price: string, allergene: list<string>}>}>
     */
    /**
     * @param bool $ocr Text stammt aus der Texterkennung: Leerzeilen sind dann kein
     *                  verlässlicher Trenner (Tesseract setzt sie auch mitten in einen
     *                  Gericht-Block) und werden ignoriert; stattdessen markiert der
     *                  Beginn einer neuen Beschreibung ("mit …", "in …") ein neues Gericht.
     */
    public static function parse(string $text, bool $ocr = false): array
    {
        // Vorverarbeitung: bereinigte Zeilen; Leerzeilen/Störzeilen als Trenner (null).
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $raw) {
            $line = self::clean($raw);
            if ($line === '' && $ocr) {
                continue;
            }
            $lines[] = ($line === '' || self::isNoise($line)) ? null : $line;
        }
        $prevClosed = false;   // vorige Zeile war eine abgeschlossene Beschreibungszeile

        $sections  = [];
        $current   = null;   // Index der aktuellen Rubrik
        $skip      = false;  // in einer Getränke-Rubrik
        $lastDish  = null;   // [sectionIdx, dishIdx]
        $descLines = 0;
        $openEnd   = false;  // vorige Zeile endet offen ("…, mit", "…,") → nächste Zeile setzt sie fort

        $newDish = static function (string $name, string $price) use (&$sections, &$current, &$lastDish, &$descLines): void {
            if ($current === null) {
                $sections[] = ['title' => self::DEFAULT_SECTION, 'dishes' => []];
                $current = count($sections) - 1;
            }
            $sections[$current]['dishes'][] = ['name' => $name, 'description' => '', 'price' => $price, 'allergene' => []];
            $lastDish  = [$current, count($sections[$current]['dishes']) - 1];
            $descLines = 0;
        };

        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            if ($line === null) {
                // Leerzeile/Störzeile beendet Beschreibung und Fortsetzung.
                $descLines  = self::MAX_DESC_LINES;
                $openEnd    = false;
                $prevClosed = false;
                continue;
            }

            [$name, $price] = self::splitPrice($line);
            $hasDish   = $lastDish !== null;
            $dishPrice = $hasDish ? $sections[$lastDish[0]]['dishes'][$lastDish[1]]['price'] : null;

            // 1) Reine Preiszeile → zum offenen Gericht (noch ohne Preis).
            if ($price !== null && $name === '') {
                if ($hasDish && $dishPrice === '' && !$skip) {
                    $sections[$lastDish[0]]['dishes'][$lastDish[1]]['price'] = $price;
                }
                $openEnd = false;
                continue;
            }

            // 2) Rubrik
            if ($price === null && !$openEnd && self::looksLikeSection($line)) {
                $skip    = self::isDrinkSection($line);
                $current = null;
                if (!$skip) {
                    $sections[] = ['title' => self::titleCase($line), 'dishes' => []];
                    $current = count($sections) - 1;
                }
                $lastDish  = null;
                $descLines = 0;
                continue;
            }

            if ($skip) {
                $openEnd = false;
                continue;
            }

            $text         = $price !== null ? $name : $line;
            $continuation = $openEnd || self::startsLowercase($text);

            // Neues Gericht ohne erkannten Namen:
            //  - Beschreibung mit Preis, obwohl das Gericht schon einen Preis hat, oder
            //  - (nur OCR) eine neue Beschreibung beginnt nach einer abgeschlossenen.
            $startsNewDescription = $ocr && $prevClosed && !$openEnd && $hasDish && $dishPrice !== ''
                && (bool) preg_match('/^(?:mit|in|auf|an|vom|von|aus)\s/u', $text);
            if ($continuation && $hasDish && !$openEnd
                && (($price !== null && $dishPrice !== '') || $startsNewDescription)) {
                $newDish(self::UNKNOWN_NAME, $price ?? '');
                $sections[$lastDish[0]]['dishes'][$lastDish[1]]['description'] = $text;
                $descLines  = 1;
                $openEnd    = self::endsOpen($text);
                $prevClosed = !$openEnd;
                continue;
            }

            // 3) Fortsetzung der Beschreibung des letzten Gerichts — trägt sie einen
            //    Preis und hat das Gericht noch keinen, gehört der Preis dazu
            //    (Layout: Name oben, Preis rechts neben der Beschreibung).
            // Auch eine groß beginnende Zeile MIT Preis gehört noch zur Beschreibung, wenn
            // wir mitten in der Beschreibung eines Gerichts ohne Preis sind
            // ("Bunter Salat / mit … karamellisierten / Zwiebeln, … 18,90").
            // Kurze Zeile ohne Komma ("Pistazien-Tiramisu 11,00") ist dagegen ein eigenes Gericht.
            $descriptionLike = $openEnd || str_contains($text, ',') || str_contains($text, '&') || mb_strlen($text) > 45;
            $insideOpenDish  = $hasDish && $dishPrice === '' && $descLines >= 1 && $descLines < self::MAX_DESC_LINES && $descriptionLike;
            // Eine klein beginnende Zeile mit Preis darf nach einer Leerzeile noch an ein
            // Gericht ohne Preis (Name stand allein in der Zeile darüber).
            $priceForOpenDish = $price !== null && $hasDish && $dishPrice === '';

            if (($continuation && $hasDish && ($descLines < self::MAX_DESC_LINES || $priceForOpenDish))
                || ($price !== null && $insideOpenDish)) {
                $d = &$sections[$lastDish[0]]['dishes'][$lastDish[1]];
                $d['description'] = trim($d['description'] . ' ' . $text);
                if ($price !== null && $d['price'] === '') {
                    $d['price'] = $price;
                }
                unset($d);
                $descLines++;
                $openEnd    = self::endsOpen($text);
                $prevClosed = !$openEnd;
                continue;
            }

            // 4) Zeile mit Preis → Gericht. Beginnt sie klein, ist es eine Beschreibung,
            //    deren Gerichtname nicht erkannt wurde → Platzhalter-Name zum Nachtragen.
            if ($price !== null) {
                if (self::startsLowercase($text)) {
                    $newDish(self::UNKNOWN_NAME, $price);
                    $sections[$lastDish[0]]['dishes'][$lastDish[1]]['description'] = $text;
                    $descLines = 1;
                } else {
                    $newDish(self::stripAdditives($text), $price);
                }
                $openEnd    = self::endsOpen($text);
                $prevClosed = false;
                continue;
            }

            // 5) Zeile ohne Preis: Name eines Gerichts, wenn darunter Beschreibung
            //    (klein beginnend) oder nur der Preis folgt; sonst Beschreibung.
            $next = null;
            for ($j = $i + 1; $j < $count && $next === null; $j++) {
                if ($lines[$j] === null) break;
                $next = $lines[$j];
            }
            $nextIsDetail = false;
            if ($next !== null) {
                [$nName, $nPrice] = self::splitPrice($next);
                $nextIsDetail = ($nPrice !== null && $nName === '') || self::startsLowercase($nName);
            }

            if ($nextIsDetail && self::looksLikeName($line)) {
                $newDish(self::stripAdditives($line), '');
                $prevClosed = false;
            } elseif ($hasDish && $descLines < self::MAX_DESC_LINES) {
                $d = &$sections[$lastDish[0]]['dishes'][$lastDish[1]];
                $d['description'] = trim($d['description'] . ' ' . $line);
                unset($d);
                $descLines++;
                $prevClosed = !self::endsOpen($line);
            }
            $openEnd = self::endsOpen($line);
        }

        // Ohne einen einzigen Preis war das keine Speisekarte (z. B. Begrüßungstext).
        $anyPrice = false;
        foreach ($sections as $sec) {
            foreach ($sec['dishes'] as $d) {
                $anyPrice = $anyPrice || $d['price'] !== '';
            }
        }
        if (!$anyPrice) {
            return [];
        }

        return array_values(array_filter($sections, static fn (array $s) => $s['dishes'] !== []));
    }

    private static function startsLowercase(string $s): bool
    {
        return (bool) preg_match('/^[\p{Ll}&+]/u', ltrim($s));
    }

    /** Zeile endet so, dass die nächste sie fortsetzt ("…, mit", "…,", "… &"). */
    private static function endsOpen(string $s): bool
    {
        return (bool) preg_match('/(?:[,&+]|\b(?:mit|und|an|auf|dazu|in|vom|von|aus|oder|sowie))\s*$/iu', rtrim($s));
    }

    /** Kann diese Zeile ein Gerichtname sein? */
    private static function looksLikeName(string $s): bool
    {
        return mb_strlen($s) <= 70
            && !str_ends_with($s, ',')
            && !str_ends_with($s, '.')
            && (bool) preg_match('/^[\p{Lu}\d"„]/u', $s);
    }

    /** @return array{0: string, 1: ?string} [Name ohne Preis, Preis oder null] */
    private static function splitPrice(string $line): array
    {
        if (preg_match(self::PRICE_TAIL, $line, $m, PREG_OFFSET_CAPTURE)) {
            $name = substr($line, 0, $m[0][1]);
            // Letzter Preis der Gruppe.
            preg_match_all('/\d{1,3}(?:[.,]\d{2}|,-)/u', $m[0][0], $all);
            $price = str_replace(',-', ',00', end($all[0]));
        } elseif (preg_match(self::PRICE_TAIL_INT, $line, $m, PREG_OFFSET_CAPTURE)) {
            $name  = substr($line, 0, $m[0][1]);
            $price = ($m['p1'][0] ?? '') !== '' ? $m['p1'][0] : $m['p2'][0];
        } else {
            return [$line, null];
        }

        return [self::stripAdditives(trim($name, " \t-–—:|")), $price];
    }

    private static function clean(string $raw): string
    {
        $s = str_replace(["\u{00A0}", "\t"], ' ', $raw);
        $s = preg_replace('/(?:\.{2,}|…+|_{2,}|·{2,}|-{3,})/u', ' ', $s) ?? $s;   // Punktlinien
        $s = preg_replace('/[¹²³⁴⁵⁶⁷⁸⁹⁰]+(?:\s*,\s*[¹²³⁴⁵⁶⁷⁸⁹⁰]+)*/u', '', $s) ?? $s; // hochgestellte Zusatzstoffe

        // OCR-Reste am Zeilenende ("… Frühlingszwiebeln =", "… |", "~").
        $s = preg_replace('/\s+[=|~_*#]+\s*$/u', '', $s) ?? $s;

        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    /** Zusatzstoff-/Allergen-Kennungen am Namensende: "(1,3,A)" oder " 1,3,a". */
    private static function stripAdditives(string $name): string
    {
        $name = preg_replace('/\s*\((?:[0-9a-z]{1,2}\s*[,\.]\s*)*[0-9a-z]{1,2}\)\s*$/iu', '', $name) ?? $name;
        $name = preg_replace('/\s+\d{1,2}(?:\s*,\s*[0-9a-z]{1,2})+\s*$/iu', '', $name) ?? $name;

        return trim($name);
    }

    private static function looksLikeSection(string $line): bool
    {
        if (mb_strlen($line) > 40 || str_ends_with($line, '.') || str_ends_with($line, ',')) {
            return false;
        }
        $letters = preg_replace('/[^\p{L}]/u', '', $line) ?? '';
        if (mb_strlen($letters) < 3) {
            return false;
        }
        if (mb_strtoupper($letters) === $letters) {
            return true;
        }
        // Nur die GANZE Zeile zählt ("Pizza" ja, "Pizza Bianca" nein — das ist ein Gericht).
        // Zusammengesetzte Rubriken wie "Suppen & Salate" werden über die Wörter geprüft.
        $words = array_map(self::fold(...), self::SECTION_WORDS);
        $parts = array_filter(preg_split('/\s*(?:&|und|\/|,)\s*/u', self::fold(trim($line))) ?: []);

        return ($parts !== [] && array_diff($parts, $words) === [])
            || self::isDrinkSection($line) && mb_strlen($line) <= 25;
    }

    private static function isDrinkSection(string $line): bool
    {
        $drinks = array_map(self::fold(...), self::DRINK_WORDS);
        foreach (preg_split('/[\s&\/,-]+/u', self::fold($line)) ?: [] as $word) {
            if (in_array($word, $drinks, true)) {
                return true;
            }
        }

        return false;
    }

    /** Klein + ohne Umlaute — OCR und schlichte Schriften liefern oft "GETRANKE" statt "GETRÄNKE". */
    private static function fold(string $s): string
    {
        return strtr(mb_strtolower($s), ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'ae' => 'a', 'oe' => 'o', 'ue' => 'u']);
    }

    private static function isNoise(string $line): bool
    {
        return (bool) preg_match(
            '/(?:www\.|https?:|@|\btel\b|\btelefon\b|\bfax\b|öffnungszeiten|\buhr\b|ruhetag|alle preise|inkl\.?\s*mwst|zusatzstoffe|allergene\s*:|^\s*[0-9a-z]{1,2}\s*[=:)]\s'
            // Zusatzstoff-Legende ("1 koffeinhaltig, 2 mit Farbstoff …"), Tabellenkopf, Kartentitel
            . '|farbstoff|konservierung|geschmacksverst|süßungsmittel|sussungsmittel|antioxidation|phenylalanin|chininhaltig|koffeinhaltig'
            . '|^nr\.?\s|euro\s*\(|^(?:speisekarte|speisen|menü|menu|karte|unsere speisekarte)$'
            . '|^unsere\s+speisen|lieferdienst|abholung'
            // Rest einer Fußnoten-Legende ("10 mit Nitritpökelsalz" / OCR: "10 mit")
            . '|^["“*]?\d{1,2}\s+(?:mit|enth)\b)/iu',
            $line,
        );
    }

    /** "VORSPEISEN" → "Vorspeisen"; gemischte Schreibweise bleibt. */
    private static function titleCase(string $line): string
    {
        $letters = preg_replace('/[^\p{L}]/u', '', $line) ?? '';
        if ($letters !== '' && mb_strtoupper($letters) === $letters) {
            return mb_convert_case(mb_strtolower($line), MB_CASE_TITLE);
        }

        return $line;
    }
}
