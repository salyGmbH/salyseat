<?php

declare(strict_types=1);

namespace App\Module\Shift\Application;

/**
 * Angefragter Planzeitraum [from, to] (Tage, beide inklusive) aus den
 * Query-Parametern der Schichtplanung. Begrenzt auf 62 Tage — die Oberfläche
 * fragt Wochen ab; ein offener Zeitraum würde sonst beliebig viele Schichten
 * und Stempelungen laden.
 */
final class ShiftDateRange
{
    private const MAX_DAYS = 62;

    private function __construct(
        public readonly \DateTimeImmutable $from,
        public readonly \DateTimeImmutable $to,
    ) {}

    /** @throws \DomainException */
    public static function fromStrings(string $from, string $to): self
    {
        $f = \DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $t = \DateTimeImmutable::createFromFormat('!Y-m-d', $to);
        if ($f === false || $t === false || $f->format('Y-m-d') !== $from || $t->format('Y-m-d') !== $to) {
            throw new \DomainException('Ungültiger Zeitraum.');
        }
        if ($t < $f || $f->diff($t)->days > self::MAX_DAYS) {
            throw new \DomainException('Der Zeitraum darf höchstens ' . self::MAX_DAYS . ' Tage umfassen.');
        }

        return new self($f, $t);
    }

    /** Planwoche Montag–Sonntag. @throws \DomainException wenn $monday kein Montag ist */
    public static function week(string $monday): self
    {
        $range = self::fromStrings($monday, $monday);
        if ($range->from->format('N') !== '1') {
            throw new \DomainException('Eine Planwoche beginnt immer am Montag.');
        }

        return new self($range->from, $range->from->modify('+6 days'));
    }

    public function weekLabel(): string
    {
        return sprintf('KW %d (%s–%s)', (int) $this->from->format('W'), $this->from->format('d.m.'), $this->to->format('d.m.Y'));
    }

    public function contains(string $isoDate): bool
    {
        return $isoDate >= $this->from->format('Y-m-d') && $isoDate <= $this->to->format('Y-m-d');
    }

    /** @return list<string> Kalendermonate "YYYY-MM", die der Zeitraum berührt */
    public function months(): array
    {
        $months = [];
        for ($m = $this->from->modify('first day of this month'); $m <= $this->to; $m = $m->modify('+1 month')) {
            $months[] = $m->format('Y-m');
        }

        return $months;
    }

    /** Exklusives Ende (Folgetag 00:00) für Zeitstempel-Abfragen. */
    public function endExclusive(): \DateTimeImmutable
    {
        return $this->to->modify('+1 day');
    }
}
