<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Datev;

/**
 * Stammdaten, die DATEV LODAS für den Import von Bewegungsdaten zwingend braucht.
 * Alle Werte vergibt das Lohnbüro/der Steuerberater — sie lassen sich NICHT aus
 * unseren Daten herleiten (insbesondere ist die DATEV-Personalnummer nicht die
 * interne Mitarbeiter-Nummer #01, #02 …). Deshalb gibt es auch keinen Fallback:
 * lieber einen Export blockieren als Stunden auf den falschen Mitarbeiter buchen.
 *
 * Längen laut LODAS-Schnittstellenhandbuch: Beraternummer 4–7 Stellen,
 * Mandantennummer 1–5 Stellen, Personalnummer 1–5 Stellen, Lohnart 1–4 Stellen.
 *
 * Nummern werden ohne führende Nullen gespeichert, damit "00014" und "14" als
 * dieselbe Personalnummer erkannt werden (sonst würde die Duplikatprüfung sie
 * nicht finden, DATEV aber beide auf denselben Mitarbeiter buchen).
 *
 * Pro Mitarbeiter lässt sich die Standard-Lohnart überschreiben (z. B. Minijob)
 * oder der Mitarbeiter ganz vom Export ausnehmen (z. B. festes Monatsgehalt —
 * dessen Stunden als Stundenlohn zu liefern, würde ihn zusätzlich bezahlen).
 */
final class DatevExportSettings
{
    /** @var array<string, string> employeeId (RFC4122) => DATEV-Personalnummer */
    private readonly array $personnelNumbers;

    /** @var array<string, string> employeeId => abweichende Lohnart */
    private readonly array $lohnarten;

    /** @var array<string, true> employeeId => vom Export ausgenommen */
    private readonly array $excluded;

    /**
     * @param array<string, string|int|null> $personnelNumbers employeeId => Personalnummer; leere Werte werden ignoriert
     * @param array<string, string|int|null> $lohnarten        employeeId => abweichende Lohnart; leer = Standard-Lohnart
     * @param list<string>                   $excluded         employeeIds, die nicht exportiert werden
     *
     * @throws \DomainException bei ungültigen oder doppelt vergebenen Nummern
     */
    private function __construct(
        private readonly ?string $beraterNr,
        private readonly ?string $mandantenNr,
        private readonly ?string $lohnartStunden,
        array $personnelNumbers = [],
        array $lohnarten = [],
        array $excluded = [],
    ) {
        self::assertDigits($beraterNr, 4, 7, 'Die Beraternummer muss aus 4 bis 7 Ziffern bestehen.');
        self::assertDigits($mandantenNr, 1, 5, 'Die Mandantennummer muss aus 1 bis 5 Ziffern bestehen.');
        self::assertDigits($lohnartStunden, 1, 4, 'Die Lohnart muss aus 1 bis 4 Ziffern bestehen.');

        $customLohnarten = [];
        foreach ($lohnarten as $employeeId => $lohnart) {
            $lohnart = self::normalize($lohnart === null ? null : (string) $lohnart);
            if ($lohnart === null) {
                continue;
            }
            self::assertDigits($lohnart, 1, 4, sprintf('Die Lohnart "%s" ist ungültig — erlaubt sind 1 bis 4 Ziffern.', $lohnart));
            $customLohnarten[(string) $employeeId] = $lohnart;
        }
        $this->lohnarten = $customLohnarten;

        $excludedMap = [];
        foreach ($excluded as $employeeId) {
            $excludedMap[(string) $employeeId] = true;
        }
        $this->excluded = $excludedMap;

        $normalized = [];
        $seen       = [];
        foreach ($personnelNumbers as $employeeId => $number) {
            $number = self::normalize($number === null ? null : (string) $number);
            if ($number === null) {
                continue;
            }
            self::assertDigits($number, 1, 5, sprintf('Die Personalnummer "%s" ist ungültig — erlaubt sind 1 bis 5 Ziffern.', $number));

            // Zwei Mitarbeiter mit derselben Personalnummer würden in DATEV zu EINEM
            // Mitarbeiter zusammengerechnet — das darf nie still passieren.
            if (isset($seen[$number])) {
                throw new \DomainException(sprintf('Die Personalnummer %s ist mehreren Mitarbeitern zugeordnet.', $number));
            }
            $seen[$number] = true;
            $normalized[(string) $employeeId] = $number;
        }
        $this->personnelNumbers = $normalized;
    }

    /**
     * Aus Rohwerten (Formular/Request) — leere Strings gelten als "nicht gesetzt",
     * führende Nullen werden entfernt.
     *
     * @param array<string, string|int|null> $personnelNumbers
     * @param array<string, string|int|null> $lohnarten
     * @param list<string>                   $excluded
     */
    public static function create(
        ?string $beraterNr,
        ?string $mandantenNr,
        ?string $lohnartStunden,
        array $personnelNumbers,
        array $lohnarten = [],
        array $excluded = [],
    ): self {
        return new self(
            self::normalize($beraterNr),
            self::normalize($mandantenNr),
            self::normalize($lohnartStunden),
            $personnelNumbers,
            $lohnarten,
            $excluded,
        );
    }

    /** @param array<string, mixed>|null $data gespeichertes Format aus toArray() */
    public static function fromArray(?array $data): self
    {
        $data ??= [];

        return self::create(
            isset($data['berater_nr']) ? (string) $data['berater_nr'] : null,
            isset($data['mandanten_nr']) ? (string) $data['mandanten_nr'] : null,
            isset($data['lohnart_stunden']) ? (string) $data['lohnart_stunden'] : null,
            is_array($data['personnel_numbers'] ?? null) ? $data['personnel_numbers'] : [],
            // Ab hier später ergänzte Felder — fehlen in älteren gespeicherten Daten.
            is_array($data['lohnarten'] ?? null) ? $data['lohnarten'] : [],
            is_array($data['excluded'] ?? null) ? array_values(array_map('strval', $data['excluded'])) : [],
        );
    }

    /**
     * @return array{berater_nr: ?string, mandanten_nr: ?string, lohnart_stunden: ?string,
     *               personnel_numbers: array<string, string>, lohnarten: array<string, string>, excluded: list<string>}
     */
    public function toArray(): array
    {
        return [
            'berater_nr'        => $this->beraterNr,
            'mandanten_nr'      => $this->mandantenNr,
            'lohnart_stunden'   => $this->lohnartStunden,
            'personnel_numbers' => $this->personnelNumbers,
            'lohnarten'         => $this->lohnarten,
            'excluded'          => array_keys($this->excluded),
        ];
    }

    /**
     * Kopie ohne alle mitarbeiterbezogenen Angaben zu $employeeId (Personalnummer,
     * eigene Lohnart, Ausschluss) — für das Löschen eines Mitarbeiters
     * (Datenminimierung, Art. 5 Abs. 1 lit. c DSGVO).
     */
    public function withoutEmployee(string $employeeId): self
    {
        $personnelNumbers = $this->personnelNumbers;
        $lohnarten        = $this->lohnarten;
        $excluded         = $this->excluded;
        unset($personnelNumbers[$employeeId], $lohnarten[$employeeId], $excluded[$employeeId]);

        return new self(
            $this->beraterNr,
            $this->mandantenNr,
            $this->lohnartStunden,
            $personnelNumbers,
            $lohnarten,
            array_keys($excluded),
        );
    }

    /** Gibt es zu diesem Mitarbeiter überhaupt gespeicherte Angaben? */
    public function hasEmployeeData(string $employeeId): bool
    {
        return isset($this->personnelNumbers[$employeeId])
            || isset($this->lohnarten[$employeeId])
            || isset($this->excluded[$employeeId]);
    }

    public function getBeraterNr(): ?string { return $this->beraterNr; }
    public function getMandantenNr(): ?string { return $this->mandantenNr; }
    public function getLohnartStunden(): ?string { return $this->lohnartStunden; }

    /** @return array<string, string> */
    public function getPersonnelNumbers(): array { return $this->personnelNumbers; }

    public function personnelNumberFor(string $employeeId): ?string
    {
        return $this->personnelNumbers[$employeeId] ?? null;
    }

    /** Abweichend hinterlegte Lohnart — null = Standard-Lohnart. */
    public function customLohnartFor(string $employeeId): ?string
    {
        return $this->lohnarten[$employeeId] ?? null;
    }

    /** Tatsächlich zu buchende Lohnart: eigene, sonst Standard. null = keine hinterlegt. */
    public function lohnartFor(string $employeeId): ?string
    {
        return $this->lohnarten[$employeeId] ?? $this->lohnartStunden;
    }

    public function isExcluded(string $employeeId): bool
    {
        return isset($this->excluded[$employeeId]);
    }

    /**
     * Sind die Kopfdaten vollständig, die jede LODAS-Datei braucht? Die Lohnart
     * gehört nicht dazu — sie wird pro Mitarbeiter geprüft (Standard ODER eigene).
     */
    public function hasCompleteHeader(): bool
    {
        return $this->beraterNr !== null && $this->mandantenNr !== null;
    }

    private static function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        // Nur reine Ziffernfolgen normalisieren — alles andere unverändert lassen,
        // damit assertDigits() es mit einer verständlichen Meldung ablehnt.
        if (ctype_digit($value)) {
            $stripped = ltrim($value, '0');
            return $stripped === '' ? '0' : $stripped;
        }
        return $value;
    }

    private static function assertDigits(?string $value, int $min, int $max, string $message): void
    {
        if ($value === null) {
            return;
        }
        // "0" ist in DATEV keine gültige Nummer — deshalb erste Ziffer 1–9.
        if (preg_match(sprintf('/^[1-9]\d{%d,%d}$/', $min - 1, $max - 1), $value) !== 1) {
            throw new \DomainException($message);
        }
    }
}
