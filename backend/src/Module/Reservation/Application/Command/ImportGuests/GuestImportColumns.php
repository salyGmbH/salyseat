<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Command\ImportGuests;

/**
 * Zielfelder des Gäste-Imports und automatische Zuordnung der CSV-Spalten.
 *
 * Die Zuordnung ist nur ein Vorschlag — der Nutzer kann sie in der Vorschau
 * ändern (Mapping: Spaltenindex → Feld). Erkennt werden die üblichen deutschen
 * und englischen Spaltennamen aus Excel-Listen und Exporten anderer Systeme.
 */
final class GuestImportColumns
{
    public const EMAIL             = 'email';
    public const NAME              = 'name';
    public const FIRST_NAME        = 'first_name';
    public const LAST_NAME         = 'last_name';
    public const PHONE             = 'phone';
    public const BIRTHDAY          = 'birthday';
    public const WEDDING_DATE      = 'wedding_date';
    public const ALLERGIES         = 'allergies';
    public const INTERNAL_NOTES    = 'internal_notes';
    public const GASTTYPEN         = 'gasttypen';
    public const HINWEISE          = 'hinweise';
    public const MARKETING_CONSENT = 'marketing_consent';

    public const FIELDS = [
        self::EMAIL, self::NAME, self::FIRST_NAME, self::LAST_NAME, self::PHONE,
        self::BIRTHDAY, self::WEDDING_DATE, self::ALLERGIES, self::INTERNAL_NOTES,
        self::GASTTYPEN, self::HINWEISE, self::MARKETING_CONSENT,
    ];

    /** Normalisierte Spaltennamen (s. normalize()) → Feld. */
    private const ALIASES = [
        self::EMAIL => ['email', 'emailadresse', 'mail', 'mailadresse', 'emailaddress', 'eMail', 'emailadr'],
        self::FIRST_NAME => ['vorname', 'firstname', 'givenname', 'vname'],
        self::LAST_NAME  => ['nachname', 'lastname', 'surname', 'familienname', 'familyname', 'nname'],
        self::NAME       => ['name', 'fullname', 'vollername', 'gast', 'gastname', 'kunde', 'kundenname', 'guest', 'guestname', 'customer', 'customername'],
        self::PHONE      => ['telefon', 'tel', 'telefonnummer', 'telnr', 'phone', 'phonenumber', 'mobil', 'mobilnummer', 'handy', 'handynummer', 'mobile', 'mobilephone'],
        self::BIRTHDAY   => ['geburtstag', 'geburtsdatum', 'birthday', 'birthdate', 'dateofbirth', 'geboren'],
        self::WEDDING_DATE => ['hochzeitstag', 'hochzeit', 'jahrestag', 'anniversary', 'weddingdate', 'wedding'],
        self::ALLERGIES  => ['allergien', 'allergie', 'unvertraeglichkeiten', 'unvertraeglichkeit', 'allergies', 'allergy', 'intolerances'],
        self::INTERNAL_NOTES => ['notiz', 'notizen', 'internenotiz', 'bemerkung', 'bemerkungen', 'kommentar', 'kommentare', 'anmerkung', 'notes', 'note', 'comment', 'comments', 'remarks'],
        self::GASTTYPEN  => ['gasttyp', 'gasttypen', 'gaestetyp', 'kategorie', 'kategorien', 'guesttype', 'guesttypes'],
        self::HINWEISE   => ['hinweis', 'hinweise', 'tags', 'merkmale'],
        self::MARKETING_CONSENT => ['werbeeinwilligung', 'einwilligung', 'newsletter', 'marketing', 'werbung', 'optin', 'consent', 'marketingconsent', 'newsletteroptin'],
    ];

    /**
     * Vorschlag: Spaltenindex → Feld. Jedes Feld höchstens einmal (erste passende
     * Spalte gewinnt), nicht erkannte Spalten fehlen im Ergebnis.
     *
     * @param list<string> $headers
     * @return array<int, string>
     */
    public static function detect(array $headers): array
    {
        $lookup = [];
        foreach (self::ALIASES as $field => $aliases) {
            foreach ($aliases as $alias) {
                $lookup[self::normalize($alias)] = $field;
            }
        }

        $mapping = [];
        $taken   = [];
        foreach ($headers as $i => $header) {
            $field = $lookup[self::normalize($header)] ?? null;
            if ($field !== null && !isset($taken[$field])) {
                $mapping[$i]    = $field;
                $taken[$field]  = true;
            }
        }
        return $mapping;
    }

    /**
     * Mapping aus dem Request prüfen. Unbekannte Felder/Indizes fallen weg, ein
     * Feld darf nur einer Spalte zugeordnet sein.
     *
     * @return array<int, string>
     * @throws \DomainException wenn keine Spalte als E-Mail zugeordnet ist
     */
    public static function sanitize(array $mapping, int $columnCount): array
    {
        $clean = [];
        $taken = [];
        foreach ($mapping as $index => $field) {
            $i = filter_var($index, FILTER_VALIDATE_INT);
            if ($i === false || $i < 0 || $i >= $columnCount) {
                continue;
            }
            if (!is_string($field) || !in_array($field, self::FIELDS, true)) {
                continue;
            }
            if (isset($taken[$field])) {
                throw new \DomainException('Jedes Feld kann nur einer Spalte zugeordnet werden.');
            }
            $clean[$i]     = $field;
            $taken[$field] = true;
        }
        if (!isset($taken[self::EMAIL])) {
            throw new \DomainException('Bitte die Spalte mit der E-Mail-Adresse zuordnen — sie ist Pflicht.');
        }
        return $clean;
    }

    /** "E-Mail-Adresse" → "emailadresse", "Unverträglichkeiten" → "unvertraeglichkeiten" */
    private static function normalize(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        return preg_replace('/[^a-z0-9]/', '', $s) ?? '';
    }
}
