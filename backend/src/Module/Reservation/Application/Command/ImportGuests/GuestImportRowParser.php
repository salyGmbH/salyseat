<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Command\ImportGuests;

use App\Shared\Phone\PhoneNumberNormalizer;

/**
 * Eine CSV-Zeile → geprüfte Gastdaten (GuestImportRow).
 *
 * Regel: Nur eine fehlende/ungültige E-Mail verwirft die Zeile (Fehler). Alles
 * andere ist optional — ein unlesbares Datum oder ein unbekannter Gasttyp wird
 * mit Warnung weggelassen, der Gast trotzdem importiert. Lieber ein Gast ohne
 * Geburtstag als 300 Zeilen, die an einem Datumsformat scheitern.
 *
 * Gasttypen/Hinweise sind beim Tenant konfigurierte Listen (uiSettings, Key +
 * Label). In der CSV stehen Labels ("Stammgast") oder Keys — beides wird
 * erkannt, Groß/Kleinschreibung egal. Neue Typen legt der Import bewusst NICHT
 * an: sonst entstünden bei Tippfehlern ("Stamgast") Dubletten in den Einstellungen.
 */
final class GuestImportRowParser
{
    /** @var array<string, string> normalisiertes Label/Key → Key */
    private array $gasttypen;
    /** @var array<string, string> */
    private array $hinweise;

    /**
     * @param list<array{key?: string, label?: string}> $gasttypen aus Tenant-uiSettings
     * @param list<array{key?: string, label?: string}> $hinweise
     */
    public function __construct(array $gasttypen, array $hinweise, private readonly \DateTimeImmutable $today = new \DateTimeImmutable('today'))
    {
        $this->gasttypen = self::catalog($gasttypen);
        $this->hinweise  = self::catalog($hinweise);
    }

    /**
     * @param list<string>       $cells
     * @param array<int, string> $mapping Spaltenindex → Feld (GuestImportColumns)
     * @throws \DomainException wenn die Zeile verworfen werden muss (E-Mail)
     */
    public function parse(array $cells, array $mapping): GuestImportRow
    {
        $v = [];
        foreach ($mapping as $index => $field) {
            $v[$field] = trim((string) ($cells[$index] ?? ''));
        }
        $warnings = [];

        // ── E-Mail (Pflicht) ──
        $email = mb_strtolower($v[GuestImportColumns::EMAIL] ?? '');
        if ($email === '') {
            throw new \DomainException('E-Mail-Adresse fehlt.');
        }
        if (strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \DomainException(sprintf('Ungültige E-Mail-Adresse „%s“.', mb_substr($email, 0, 80)));
        }
        if (str_ends_with($email, '@noemail.local')) {
            // Interner Platzhalter für Gäste ohne E-Mail — darf nicht von außen kommen
            throw new \DomainException('Platzhalter-Adresse kann nicht importiert werden.');
        }

        // ── Name: "Name" oder Vorname + Nachname ──
        $name = $v[GuestImportColumns::NAME] ?? '';
        if ($name === '') {
            $name = trim(($v[GuestImportColumns::FIRST_NAME] ?? '') . ' ' . ($v[GuestImportColumns::LAST_NAME] ?? ''));
        }
        $name = preg_replace('/\s+/u', ' ', $name) ?? $name;
        if (mb_strlen($name) > 255) {
            $name = mb_substr($name, 0, 255);
            $warnings[] = 'Name gekürzt (zu lang).';
        }

        // ── Telefon ──
        $phone = null;
        $rawPhone = $v[GuestImportColumns::PHONE] ?? '';
        if ($rawPhone !== '') {
            $normalized = PhoneNumberNormalizer::normalize($rawPhone);
            // Wie überall im System: nicht parsebare Nummern bleiben als Rohwert
            // erhalten (PhoneNumberNormalizer) — nur die Spaltenlänge ist hart.
            if ($normalized === null || mb_strlen($normalized) > 20) {
                $warnings[] = sprintf('Telefonnummer „%s“ nicht übernommen (zu lang).', mb_substr($rawPhone, 0, 40));
            } else {
                $phone = $normalized;
            }
        }

        // ── Daten ──
        $birthday    = $this->date($v[GuestImportColumns::BIRTHDAY] ?? '', 'Geburtstag', $warnings);
        $weddingDate = $this->date($v[GuestImportColumns::WEDDING_DATE] ?? '', 'Hochzeitstag', $warnings);

        // ── Freitexte ──
        $allergies     = self::text($v[GuestImportColumns::ALLERGIES] ?? '');
        $internalNotes = self::text($v[GuestImportColumns::INTERNAL_NOTES] ?? '');

        // ── Gasttypen / Hinweise ──
        $gasttypen = $this->tags($v[GuestImportColumns::GASTTYPEN] ?? '', $this->gasttypen, 'Gasttyp', $warnings);
        $hinweise  = $this->tags($v[GuestImportColumns::HINWEISE] ?? '', $this->hinweise, 'Hinweis', $warnings);

        // ── Werbe-Einwilligung (null = keine Angabe in der Zeile) ──
        $consent = null;
        $rawConsent = mb_strtolower($v[GuestImportColumns::MARKETING_CONSENT] ?? '');
        if ($rawConsent !== '') {
            if (in_array($rawConsent, ['ja', 'j', 'yes', 'y', 'x', '1', 'true', 'wahr'], true)) {
                $consent = true;
            } elseif (in_array($rawConsent, ['nein', 'n', 'no', '0', 'false', 'falsch', '-'], true)) {
                $consent = false;
            } else {
                // Unklar → wie "nein" behandeln (Einwilligung muss eindeutig sein)
                $consent = false;
                $warnings[] = sprintf('Werbe-Einwilligung „%s“ nicht eindeutig — als „nein“ gewertet.', mb_substr($rawConsent, 0, 20));
            }
        }

        return new GuestImportRow(
            email:            $email,
            name:             $name,
            phone:            $phone,
            birthday:         $birthday,
            weddingDate:      $weddingDate,
            allergies:        $allergies,
            internalNotes:    $internalNotes,
            gasttypen:        $gasttypen,
            hinweise:         $hinweise,
            marketingConsent: $consent,
            warnings:         $warnings,
        );
    }

    /**
     * Akzeptiert 15.10.1985, 15.10.85, 1985-10-15, 15/10/1985, 15-10-1985.
     * Zweistellige Jahre: > aktuelles Jahr → 19xx (Geburtstage liegen in der Vergangenheit).
     */
    private function date(string $raw, string $label, array &$warnings): ?\DateTimeImmutable
    {
        if ($raw === '') {
            return null;
        }
        // Excel hängt bei Datumsspalten manchmal " 00:00:00" an
        $clean = preg_replace('/[ T]\d{1,2}:\d{2}(:\d{2})?.*$/', '', $raw) ?? $raw;

        // Zweistelliges Jahr explizit erkennen — "Y" akzeptiert auch "85" (→ Jahr 0085)
        $formats = preg_match('/^\d{1,2}[.\/-]\d{1,2}[.\/-]\d{2}$/', $clean)
            ? ['!d.m.y', '!d/m/y', '!d-m-y']
            : ['!d.m.Y', '!Y-m-d', '!d/m/Y', '!d-m-Y'];

        $date = null;
        foreach ($formats as $format) {
            $d = \DateTimeImmutable::createFromFormat($format, $clean);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($d !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                $date = $d;
                if (str_ends_with($format, 'y') && (int) $d->format('Y') > (int) $this->today->format('Y')) {
                    $date = $d->modify('-100 years');
                }
                break;
            }
        }

        $year = $date !== null ? (int) $date->format('Y') : 0;
        if ($date === null || $year < 1900 || $date > $this->today) {
            $warnings[] = sprintf('%s „%s“ nicht übernommen (Format TT.MM.JJJJ erwartet).', $label, mb_substr($raw, 0, 20));
            return null;
        }
        return $date;
    }

    /**
     * @param array<string, string> $catalog
     * @return list<string> Keys
     */
    private function tags(string $raw, array $catalog, string $label, array &$warnings): array
    {
        if ($raw === '') {
            return [];
        }
        $keys = [];
        $unknown = [];
        foreach (preg_split('/[,;|]/', $raw) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $key = $catalog[self::norm($part)] ?? null;
            if ($key === null) {
                $unknown[] = $part;
            } elseif (!in_array($key, $keys, true)) {
                $keys[] = $key;
            }
        }
        if ($unknown !== []) {
            $warnings[] = sprintf('%s „%s“ ist in den Einstellungen nicht angelegt — nicht übernommen.', $label, mb_substr(implode(', ', $unknown), 0, 80));
        }
        return $keys;
    }

    private static function text(string $raw): ?string
    {
        $raw = trim($raw);
        return $raw === '' ? null : mb_substr($raw, 0, 5000);
    }

    /** @return array<string, string> */
    private static function catalog(array $items): array
    {
        $map = [];
        foreach ($items as $item) {
            $key = is_array($item) ? (string) ($item['key'] ?? '') : '';
            if ($key === '') {
                continue;
            }
            $map[self::norm($key)] = $key;
            if (!empty($item['label'])) {
                $map[self::norm((string) $item['label'])] = $key;
            }
        }
        return $map;
    }

    private static function norm(string $s): string
    {
        return mb_strtolower(trim($s));
    }
}
