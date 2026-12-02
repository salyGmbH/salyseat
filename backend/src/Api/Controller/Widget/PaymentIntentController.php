<?php

declare(strict_types=1);

namespace App\Api\Controller\Widget;

use App\Module\Payment\Domain\Gateway\PaymentGatewayInterface;
use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * POST /api/v1/widget/payment-intent
 *
 * Erstellt einen Stripe PaymentIntent für eine bestehende Reservierung.
 * Gibt den client_secret zurück, den das Widget an Stripe.js übergibt.
 * Öffentlich — gesichert über den Reservierungs-Token.
 */
#[Route('/payment-intent')]
class PaymentIntentController extends AbstractController
{
    private const DEFAULT_AMOUNT_CENTS = 1000;  // 10,00 €
    private const CURRENCY             = 'eur';

    public function __construct(
        private readonly PaymentGatewayInterface $payment,
        private readonly EntityManagerInterface  $em,
    ) {}

    #[Route('', name: 'widget_payment_intent_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data  = json_decode($request->getContent(), true) ?? [];
        $token = $data['reservation_token'] ?? null;

        if (!$token || !is_string($token)) {
            return $this->json(['error' => 'reservation_token fehlt.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $reservation = $this->em->getRepository(Reservation::class)
            ->findOneBy(['token' => $token]);

        if ($reservation === null) {
            return $this->json(['error' => 'Reservierung nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        if (in_array($reservation->getStatus(), ['cancelled', 'no_show', 'completed'], true)) {
            return $this->json(['error' => 'Diese Reservierung ist nicht mehr aktiv.'], Response::HTTP_CONFLICT);
        }

        $tenant = $reservation->getVenue()->getTenant();

        // Zahlungsart und Betrag bestimmt der SERVER aus den Tenant-Einstellungen —
        // nicht der Client. Früher wählte das Widget per `mode` selbst zwischen
        // Anzahlung und No-Show-Schutz (mit unterschiedlichen Beträgen); wer die API
        // direkt aufrief, konnte sich den günstigeren Betrag aussuchen. Die Regel
        // spiegelt start.component.ts (needsAuthorize / needsCharge).
        $mode = $this->resolveMode($tenant, $reservation);
        if ($mode === null) {
            return $this->json(['error' => 'Für diese Reservierung ist keine Zahlung erforderlich.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (in_array($reservation->getPaymentStatus(), ['paid', 'authorized', 'captured'], true)) {
            return $this->json(['error' => 'Für diese Reservierung wurde bereits bezahlt.'], Response::HTTP_CONFLICT);
        }

        $captureImmediately = $mode !== 'authorize';
        $amountCents        = $captureImmediately ? $this->resolveAmount($tenant) : $this->resolveNoShowAmount($tenant);

        // Bereits angelegten, noch offenen Intent wiederverwenden statt bei jedem
        // Aufruf einen neuen zu erzeugen. Ein neuer Intent überschrieb die
        // gespeicherte Intent-ID: eine schon bezahlte Zahlung wurde dann bei
        // Capture/Refund nicht mehr gefunden, und derselbe Gast konnte doppelt
        // zahlen.
        $existingId = $reservation->getPaymentIntentId();
        if ($existingId !== null) {
            $reuse = $this->reuseOrRelease($reservation, $existingId, $captureImmediately, $amountCents);
            if ($reuse instanceof JsonResponse) {
                return $reuse;
            }
        }

        try {
            $result = $this->payment->createPaymentIntent(
                amountCents:       $amountCents,
                currency:          self::CURRENCY,
                captureImmediately: $captureImmediately,
                description: sprintf(
                    'Reservierung %s — %s (%d Pers.) am %s',
                    $reservation->getToken(),
                    $reservation->getGuestName(),
                    $reservation->getPartySize(),
                    $reservation->getStartsAt()->format('d.m.Y H:i'),
                ),
                metadata: [
                    'reservation_token' => $reservation->getToken(),
                    'reservation_id'    => $reservation->getId()->toRfc4122(),
                    'tenant_id'         => $tenant->getId()->toRfc4122(),
                ],
            );
        } catch (\Throwable $e) {
            return $this->json(
                ['error' => 'Zahlung konnte nicht initialisiert werden. Bitte erneut versuchen.'],
                Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }

        $reservation->setPaymentIntent($result['intentId'], $captureImmediately ? 'automatic' : 'manual');
        $this->em->flush();

        return $this->paymentResponse($result['clientSecret'], $amountCents);
    }

    /**
     * 'authorize' (No-Show-Schutz), 'charge' (Anzahlung) oder null (keine Zahlung
     * nötig). No-Show-Schutz hat Vorrang vor der Sofortzahlung; im Modus
     * 'risk_based' zählt die bei der Buchung getroffene Entscheidung.
     */
    private function resolveMode(Tenant $tenant, Reservation $reservation): ?string
    {
        $settings = $tenant->getUiSettings() ?? [];

        if (empty($settings['stripeSettings']['publishableKey'])) {
            return null;
        }

        $fn = $settings['widgetFunctional'] ?? [];

        $depositRequired = !empty($fn['noShowSchutzAktiv']) && (
            ($fn['noShowMode'] ?? 'always') === 'risk_based' ? $reservation->isDepositRequired() : true
        );
        if ($depositRequired) {
            return 'authorize';
        }

        if (!empty($fn['zahlungAktiv']) && !empty($fn['zahlungPflicht'])) {
            return 'charge';
        }

        return null;
    }

    /**
     * Prüft einen bereits gespeicherten Intent bei Stripe.
     *  - schon bezahlt/autorisiert → Status nachziehen (Webhook evtl. verpasst), 409
     *  - noch offen und passend    → dieselbe Antwort wie beim ersten Mal
     *  - offen, aber unpassend     → alten Intent stornieren, neuer wird angelegt
     *  - nicht abrufbar/storniert  → neuer wird angelegt
     */
    private function reuseOrRelease(Reservation $reservation, string $intentId, bool $captureImmediately, int $amountCents): ?JsonResponse
    {
        try {
            $existing = $this->payment->retrievePaymentIntent($intentId);
        } catch (\Throwable) {
            return null;
        }

        switch ($existing['status']) {
            case 'succeeded':
                $reservation->markPaymentPaid();
                $this->em->flush();

                return $this->json(['error' => 'Für diese Reservierung wurde bereits bezahlt.'], Response::HTTP_CONFLICT);

            case 'requires_capture':
                $reservation->markPaymentAuthorized();
                $this->em->flush();

                return $this->json(['error' => 'Für diese Reservierung wurde bereits bezahlt.'], Response::HTTP_CONFLICT);

            case 'processing':
                return $this->json(['error' => 'Die Zahlung wird gerade verarbeitet. Bitte einen Moment warten.'], Response::HTTP_CONFLICT);

            case 'requires_payment_method':
            case 'requires_confirmation':
            case 'requires_action':
                $sameKind = ($existing['captureMethod'] === 'manual') === !$captureImmediately;
                if ($sameKind && $existing['amountCents'] === $amountCents && !empty($existing['clientSecret'])) {
                    return $this->paymentResponse($existing['clientSecret'], $amountCents);
                }

                // Betrag/Art passen nicht mehr (Einstellungen geändert): alten Intent
                // schließen, damit er nicht parallel noch bezahlbar bleibt.
                try {
                    $this->payment->releasePayment($intentId);
                } catch (\Throwable) {
                    // bereits geschlossen — egal
                }
                break;
        }

        return null;
    }

    private function paymentResponse(string $clientSecret, int $amountCents): JsonResponse
    {
        return $this->json([
            'client_secret' => $clientSecret,
            'amount_cents'  => $amountCents,
            'currency'      => self::CURRENCY,
        ]);
    }

    private function resolveAmount(Tenant $tenant): int
    {
        $settings    = $tenant->getUiSettings() ?? [];
        $amountCents = (int) ($settings['widgetFunctional']['zahlungBetragCents'] ?? 0);
        return $amountCents > 0 ? $amountCents : self::DEFAULT_AMOUNT_CENTS;
    }

    private function resolveNoShowAmount(Tenant $tenant): int
    {
        $settings    = $tenant->getUiSettings() ?? [];
        $amountCents = (int) ($settings['widgetFunctional']['noShowBetragCents'] ?? 0);
        return $amountCents > 0 ? $amountCents : self::DEFAULT_AMOUNT_CENTS;
    }
}
