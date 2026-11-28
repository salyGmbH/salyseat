<?php

declare(strict_types=1);

namespace App\Module\Reservation\Domain\Service;

use App\Module\Reservation\Domain\Entity\Guest;

/**
 * Berechnet für eine einzelne Buchung einen transparenten Risiko-Punktwert
 * (0-100), der entscheidet, ob eine No-Show-Kartenanzahlung sinnvoll ist —
 * Alternative zum starren Tenant-Schalter "immer Anzahlung", der jeden Gast
 * gleich behandelt. Bewusst KEIN gelerntes/ML-Modell: die Datenmenge eines
 * einzelnen Restaurants reicht dafür nicht aus, und ein transparentes
 * Punktesystem lässt sich im Support nachvollziehen ("warum musste ich
 * anzahlen?"), ein Black-Box-Score nicht.
 *
 * Die Gewichte sind bewusst grobe, nachvollziehbare Heuristiken auf Basis
 * branchenüblicher No-Show-Muster (spontane/sehr weit vorausbuchte
 * Reservierungen, große Gruppen, unbekannte/unzuverlässige Gäste) — kein
 * Anspruch auf statistische Exaktheit. Der Tenant kann über den Schwellenwert
 * (nicht über diese Gewichte) die Empfindlichkeit selbst steuern.
 */
final class NoShowRiskScorer
{
    private const MAX_SCORE = 100;

    // Gast-Historie
    private const NEW_GUEST_POINTS       = 15; // kein Track-Record vorhanden — weder gut noch schlecht
    private const UNRELIABLE_SCALE       = 0.6; // je Prozentpunkt unter 100% Zuverlässigkeit

    // Vorlaufzeit
    private const LAST_MINUTE_HOURS      = 3;   // < 3 Std. vor der Reservierung gebucht
    private const LAST_MINUTE_POINTS     = 20;
    private const FAR_FUTURE_DAYS        = 30;  // > 30 Tage im Voraus gebucht
    private const FAR_FUTURE_POINTS      = 10;

    // Personenzahl
    private const LARGE_GROUP_SIZE       = 8;
    private const LARGE_GROUP_POINTS     = 15;
    private const MEDIUM_GROUP_SIZE      = 6;
    private const MEDIUM_GROUP_POINTS    = 8;

    public function score(Guest $guest, \DateTimeImmutable $startsAt, int $partySize, \DateTimeImmutable $now): NoShowRiskResult
    {
        $breakdown = [];

        $guestPoints = $this->guestHistoryPoints($guest);
        if ($guestPoints > 0) {
            $breakdown['guest_history'] = $guestPoints;
        }

        $leadTimePoints = $this->leadTimePoints($startsAt, $now);
        if ($leadTimePoints > 0) {
            $breakdown['lead_time'] = $leadTimePoints;
        }

        $groupPoints = $this->partySizePoints($partySize);
        if ($groupPoints > 0) {
            $breakdown['party_size'] = $groupPoints;
        }

        $total = min(self::MAX_SCORE, $guestPoints + $leadTimePoints + $groupPoints);

        return new NoShowRiskResult($total, $breakdown);
    }

    private function guestHistoryPoints(Guest $guest): int
    {
        if ($guest->getTotalReservations() === 0) {
            return self::NEW_GUEST_POINTS;
        }

        $reliability = $guest->getReliabilityScore(); // 0-100, 100 = nie No-Show
        if ($reliability >= 100) {
            return 0;
        }

        return (int) round((100 - $reliability) * self::UNRELIABLE_SCALE);
    }

    private function leadTimePoints(\DateTimeImmutable $startsAt, \DateTimeImmutable $now): int
    {
        $leadHours = ($startsAt->getTimestamp() - $now->getTimestamp()) / 3600;

        if ($leadHours < self::LAST_MINUTE_HOURS) {
            return self::LAST_MINUTE_POINTS;
        }
        if ($leadHours > self::FAR_FUTURE_DAYS * 24) {
            return self::FAR_FUTURE_POINTS;
        }

        return 0;
    }

    private function partySizePoints(int $partySize): int
    {
        if ($partySize >= self::LARGE_GROUP_SIZE) {
            return self::LARGE_GROUP_POINTS;
        }
        if ($partySize >= self::MEDIUM_GROUP_SIZE) {
            return self::MEDIUM_GROUP_POINTS;
        }

        return 0;
    }
}