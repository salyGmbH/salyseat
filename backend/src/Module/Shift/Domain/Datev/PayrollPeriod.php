<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Datev;

/**
 * Abrechnungsmonat. LODAS rechnet monatsweise ab — ein freier Von/Bis-Zeitraum
 * wäre für den Import sinnlos (und würde bei Überlappung doppelt gebucht).
 *
 * Grenzen als naive Ortszeit (Europe/Berlin), genau wie die Stempelzeiten in
 * der DB liegen (s. Kernel::boot()).
 */
final class PayrollPeriod
{
    private function __construct(
        private readonly int $year,
        private readonly int $month,
    ) {}

    /** @throws \DomainException bei ungültigem Format */
    public static function fromString(string $value): self
    {
        if (preg_match('/^(\d{4})-(\d{2})$/', trim($value), $m) !== 1) {
            throw new \DomainException('Bitte einen gültigen Abrechnungsmonat wählen.');
        }
        $year  = (int) $m[1];
        $month = (int) $m[2];
        if ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
            throw new \DomainException('Bitte einen gültigen Abrechnungsmonat wählen.');
        }

        return new self($year, $month);
    }

    /** Erster Tag 00:00 (inklusiv). */
    public function start(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $this->year, $this->month));
    }

    /** Erster Tag des Folgemonats 00:00 (exklusiv). */
    public function endExclusive(): \DateTimeImmutable
    {
        return $this->start()->modify('first day of next month');
    }

    /** Ist der Monat zum Zeitpunkt $now vollständig vorbei? */
    public function isClosedAt(\DateTimeImmutable $now): bool
    {
        return $now >= $this->endExclusive();
    }
    public function toString(): string
    {
        return sprintf('%04d-%02d', $this->year, $this->month);
    }
}
