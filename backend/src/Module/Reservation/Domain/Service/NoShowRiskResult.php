<?php

declare(strict_types=1);

namespace App\Module\Reservation\Domain\Service;

/** Ergebnis von NoShowRiskScorer::score() — Gesamtpunktzahl + Aufschlüsselung für Logging/Nachvollziehbarkeit. */
final class NoShowRiskResult
{
    /** @param array<string, int> $breakdown Punkte je Faktor, nur wenn > 0 */
    public function __construct(
        public readonly int $total,
        public readonly array $breakdown,
    ) {}

    public function exceeds(int $threshold): bool
    {
        return $this->total >= $threshold;
    }
}