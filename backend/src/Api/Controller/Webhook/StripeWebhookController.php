<?php

declare(strict_types=1);

namespace App\Api\Controller\Webhook;

use App\Module\Payment\Domain\Gateway\PaymentGatewayInterface;
use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Voucher\Application\VoucherEmailNotifier;
use App\Module\Voucher\Domain\Entity\Voucher;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /api/v1/webhook/stripe
 *
 * Empfängt Stripe-Webhook-Events, verifiziert die Signatur und
 * aktualisiert den Zahlungsstatus der Reservierung.
 * Öffentlich — gesichert durch Stripe-Signaturprüfung (STRIPE_WEBHOOK_SECRET).
 */
#[Route('/api/v1/webhook/stripe', name: 'webhook_stripe', methods: ['POST'])]
class StripeWebhookController extends AbstractController
{
    public function __construct(
        private readonly PaymentGatewayInterface $payment,
        private readonly EntityManagerInterface  $em,
        private readonly LoggerInterface         $logger,
        private readonly VoucherEmailNotifier    $voucherNotifier,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $payload   = $request->getContent();
        $sigHeader = $request->headers->get('Stripe-Signature', '');

        try {
            $event = $this->payment->constructWebhookEvent($payload, $sigHeader);
        } catch (\Throwable $e) {
            $this->logger->warning('Stripe-Webhook: Signaturprüfung fehlgeschlagen', [
                'error' => $e->getMessage(),
            ]);
            return $this->json(['error' => 'Webhook-Signatur ungültig.'], Response::HTTP_BAD_REQUEST);
        }

        $intent = $event->data->object ?? null;

        $this->logger->info('Stripe-Webhook empfangen', [
            'type'      => $event->type,
            'intent_id' => $intent->id ?? null,
        ]);

        match ($event->type) {
            'payment_intent.succeeded'                => $this->handleSucceeded($intent),
            'payment_intent.amount_capturable_updated'=> $this->handleAuthorized($intent),
            'payment_intent.payment_failed'           => $this->handleFailed($intent),
            'charge.refunded'                         => $this->handleRefunded($intent),
            default                                   => null,
        };

        return $this->json(['received' => true]);
    }

    private function findReservation(object $intent): ?Reservation
    {
        $token = $intent->metadata['reservation_token'] ?? null;
        if (!$token) {
            $this->logger->warning('Stripe-Webhook: kein reservation_token in Metadaten', [
                'intent_id' => $intent->id ?? null,
            ]);
            return null;
        }

        $reservation = $this->em->getRepository(Reservation::class)->findOneBy(['token' => $token]);

        if ($reservation === null) {
            $this->logger->warning('Stripe-Webhook: Reservierung zum Token nicht gefunden', [
                'token'     => $token,
                'intent_id' => $intent->id ?? null,
            ]);
        }

        return $reservation;
    }

    private function findVoucher(object $intent): ?Voucher
    {
        $token = $intent->metadata['voucher_token'] ?? null;
        if (!$token) return null;

        $voucher = $this->em->getRepository(Voucher::class)->findOneBy(['token' => $token]);

        if ($voucher === null) {
            $this->logger->warning('Stripe-Webhook: Gutschein zum Token nicht gefunden', [
                'token'     => $token,
                'intent_id' => $intent->id ?? null,
            ]);
        }

        return $voucher;
    }

    private function handleSucceeded(object $intent): void
    {
        if (($intent->metadata['type'] ?? null) === 'voucher') {
            $this->handleVoucherSucceeded($intent);
            return;
        }

        $reservation = $this->findReservation($intent);
        if (!$reservation) return;

        $reservation->markPaymentPaid();

        // Reservierung automatisch bestätigen wenn sie noch pending ist
        if ($reservation->isPending()) {
            $reservation->confirm();
        }

        $this->em->flush();
    }

    /**
     * Aktiviert einen per Widget gekauften Gutschein erst hier, nach
     * signaturgeprüfter Zahlungsbestätigung durch Stripe — siehe
     * Voucher::markPendingPayment()/activateAfterPayment() für die Begründung.
     * activateAfterPayment() ist idempotent (Stripe kann denselben Webhook
     * mehrfach zustellen), deshalb wird die Mail nur beim ersten Mal verschickt.
     */
    private function handleVoucherSucceeded(object $intent): void
    {
        $voucher = $this->findVoucher($intent);
        if (!$voucher) return;

        if ($voucher->activateAfterPayment()) {
            $this->em->flush();
            $this->voucherNotifier->notify($voucher, $voucher->getTenant());
        }
    }

    private function handleAuthorized(object $intent): void
    {
        $reservation = $this->findReservation($intent);
        if (!$reservation) return;

        $reservation->markPaymentAuthorized();
        $this->em->flush();
    }

    private function handleFailed(object $intent): void
    {
        if (($intent->metadata['type'] ?? null) === 'voucher') {
            // Stripe feuert payment_intent.payment_failed pro fehlgeschlagenem
            // Versuch (falsche Kartendaten etc.), nicht erst wenn der Kunde
            // endgültig aufgibt — derselbe PaymentIntent kann danach erneut
            // versucht werden. Der zugehörige Gutschein bleibt daher bewusst
            // 'pending_payment' stehen, statt ihn hier zu löschen; sonst würde
            // ein Tippfehler beim ersten Versuch dem Kunden mitten im Retry den
            // Gutschein unter den Füßen wegziehen. Endgültig abgebrochene
            // Käufe bleiben als 'pending_payment' liegen (aus der
            // Admin-Übersicht ausgeblendet) — Aufräumen alter Karteileichen ist
            // ein separates Aufgabenfeld (z.B. per Cron), kein Sicherheitsthema.
            return;
        }

        $reservation = $this->findReservation($intent);
        if (!$reservation) return;

        // Stripe garantiert keine Zustellreihenfolge: ein verspätet eintreffendes
        // 'payment_failed' (früherer Fehlversuch) darf eine inzwischen bestätigte
        // oder bewusst beendete Zahlung nicht auf 'failed' zurückstufen.
        if (in_array($reservation->getPaymentStatus(), ['paid', 'authorized', 'captured', 'refunded', 'released'], true)) {
            return;
        }

        $reservation->markPaymentFailed();
        $this->em->flush();
    }

    private function handleRefunded(object $charge): void
    {
        // charge.refunded hat keine reservation_token metadata — über payment_intent_id suchen
        $intentId = $charge->payment_intent ?? null;
        if (!$intentId) return;

        $reservation = $this->em->getRepository(Reservation::class)
            ->findOneBy(['paymentIntentId' => $intentId]);

        if (!$reservation) return;

        $reservation->markPaymentRefunded();
        $this->em->flush();
    }
}
