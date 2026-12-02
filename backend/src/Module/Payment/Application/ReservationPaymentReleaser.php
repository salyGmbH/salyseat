<?php

declare(strict_types=1);

namespace App\Module\Payment\Application;

use App\Module\Payment\Domain\Gateway\PaymentGatewayInterface;
use App\Module\Reservation\Domain\Entity\Reservation;
use Psr\Log\LoggerInterface;

/**
 * Gibt beim Stornieren einer Reservierung eine noch OFFENE Zahlung frei:
 *  - 'authorized' — Karte ist für den No-Show-Schutz belegt (kein Geld bewegt)
 *  - 'pending'    — Intent wurde angelegt, aber noch nicht bezahlt
 *
 * Vorher blieb die Kartenreservierung bis zum Ablauf bei Stripe bestehen und ein
 * offener Intent blieb weiter bezahlbar, obwohl die Reservierung storniert war.
 * Bereits EINGEZOGENE Beträge (Anzahlung 'paid', 'captured') werden bewusst NICHT
 * automatisch erstattet — ob eine Anzahlung verfällt, ist eine Geschäftsregel des
 * Restaurants, keine technische Entscheidung.
 *
 * Best effort: Ein Fehler bei Stripe darf die Stornierung nicht verhindern; er
 * wird nur protokolliert.
 */
final class ReservationPaymentReleaser
{
    public function __construct(
        private readonly PaymentGatewayInterface $payment,
        private readonly LoggerInterface $logger,
    ) {}

    public function releaseIfHeld(Reservation $reservation): void
    {
        $intentId = $reservation->getPaymentIntentId();
        if ($intentId === null || !in_array($reservation->getPaymentStatus(), ['authorized', 'pending'], true)) {
            return;
        }

        try {
            $this->payment->releasePayment($intentId);
            $reservation->markPaymentReleased();
            $this->logger->info('Zahlung bei Stornierung freigegeben', [
                'reservation_id' => $reservation->getId()->toRfc4122(),
                'intent_id'      => $intentId,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('Zahlung konnte bei Stornierung nicht freigegeben werden', [
                'reservation_id' => $reservation->getId()->toRfc4122(),
                'intent_id'      => $intentId,
                'error'          => $e->getMessage(),
            ]);
        }
    }
}
