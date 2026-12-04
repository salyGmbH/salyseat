<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Command\ImportGuests;

/** Ergebnis von Vorschau (dryRun) und Import — beide zählen identisch. */
final class ImportGuestsResult
{
    /** Höchstens so viele Einzelmeldungen zurückgeben (Rest nur gezählt). */
    public const MAX_MESSAGES = 200;

    public int $rows      = 0;
    public int $created   = 0;
    public int $updated   = 0;
    public int $unchanged = 0;
    public int $skipped   = 0;
    public int $errorCount   = 0;
    public int $warningCount = 0;
    /** Neue Gäste, die Werbe-Mails bekommen dürfen (Einwilligung bestätigt). */
    public int $marketingAllowed = 0;

    /** @var list<array{row: int, message: string}> */
    public array $errors = [];
    /** @var list<array{row: int, message: string}> */
    public array $warnings = [];
    /** @var list<array<string, string|null>> erste Zeilen zur Kontrolle der Zuordnung */
    public array $sample = [];

    public function __construct(public readonly bool $dryRun) {}

    public function error(int $row, string $message): void
    {
        $this->skipped++;
        $this->errorCount++;
        if (count($this->errors) < self::MAX_MESSAGES) {
            $this->errors[] = ['row' => $row, 'message' => $message];
        }
    }

    public function warning(int $row, string $message): void
    {
        $this->warningCount++;
        if (count($this->warnings) < self::MAX_MESSAGES) {
            $this->warnings[] = ['row' => $row, 'message' => $message];
        }
    }

    public function toArray(): array
    {
        return [
            'dry_run'           => $this->dryRun,
            'rows'              => $this->rows,
            'created'           => $this->created,
            'updated'           => $this->updated,
            'unchanged'         => $this->unchanged,
            'skipped'           => $this->skipped,
            'marketing_allowed' => $this->marketingAllowed,
            'error_count'       => $this->errorCount,
            'warning_count'     => $this->warningCount,
            'errors'            => $this->errors,
            'warnings'          => $this->warnings,
            'sample'            => $this->sample,
        ];
    }
}
