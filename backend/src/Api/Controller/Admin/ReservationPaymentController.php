<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Module\Audit\Application\AuditActorResolver;
use App\Module\Audit\Application\AuditLogger;
use App\Module\Audit\Application\StaffIdCheckPolicy;
use App\Module\Audit\Domain\Entity\AuditLogEntry;
use App\Module\Payment\Domain\Gateway\PaymentGatewayInterface;
use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * Stripe-Zahlungsaktionen für Admin-Nutzer.
 *
 * POST /api/v1/admin/reservations/{id}/payment/capture  → Betrag einziehen (No-Show)
 * POST /api/v1/admin/reservations/{id}/payment/release  → Autorisierung freigeben (Gast erschienen)
 */
#[Route('/reservations/{id}/payment')]
class ReservationPaymentController extends AbstractController
{
    public function __construct(
        private readonly PaymentGatewayInterface $payment,
        private readonly EntityManagerInterface  $em,
        private readonly AuditActorResolver      $actorResolver,
        private readonly AuditLogger             $auditLogger,
    ) {}

    /** Audit-Trail: wer hat die Anzahlung eingezogen/freigegeben (Mitarbeiter-ID-Abfrage). */
    private function audit(Reservation $reservation, User $user, Request $request, string $action): void
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return;
        }
        $data = json_decode($request->getContent(), true) ?? [];
        $this->auditLogger->record(
            StaffIdCheckPolicy::RESERVATION_PAYMENT,
            $tenant,
            AuditLogEntry::ENTITY_RESERVATION,
            $reservation->getId(),
            $action,
            $this->actorResolver->resolve($user, $tenant, is_array($data) ? $data : []),
        );
    }

    #[Route('/capture', name: 'admin_reservation_payment_capture', methods: ['POST'])]
    public function capture(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $reservation = $this->findReservation($id, $user);
        if (!$reservation) {
            return $this->json(['error' => 'Reservierung nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $intentId = $reservation->getPaymentIntentId();
        if (!$intentId || $reservation->getPaymentStatus() !== 'authorized') {
            return $this->json(['error' => 'Keine autorisierte Zahlung vorhanden.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->payment->capturePayment($intentId);
        } catch (\Throwable) {
            return $this->json(['error' => 'Betrag konnte nicht eingezogen werden.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $reservation->markPaymentCaptured();
        $this->em->flush();
        $this->audit($reservation, $user, $request, 'payment_captured');

        return $this->json(['status' => 'captured']);
    }

    #[Route('/release', name: 'admin_reservation_payment_release', methods: ['POST'])]
    public function release(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $reservation = $this->findReservation($id, $user);
        if (!$reservation) {
            return $this->json(['error' => 'Reservierung nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $intentId = $reservation->getPaymentIntentId();
        if (!$intentId || $reservation->getPaymentStatus() !== 'authorized') {
            return $this->json(['error' => 'Keine autorisierte Zahlung vorhanden.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->payment->releasePayment($intentId);
        } catch (\Throwable) {
            return $this->json(['error' => 'Freigabe fehlgeschlagen.'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $reservation->markPaymentReleased();
        $this->em->flush();
        $this->audit($reservation, $user, $request, 'payment_released');

        return $this->json(['status' => 'released']);
    }

    /**
     * Tenant-Isolation: Die Reservierung muss zum Tenant des eingeloggten
     * Admins gehören. Ohne diese Prüfung konnte jeder Admin per UUID bei
     * FREMDEN Reservierungen Zahlungen einziehen oder freigeben. Ein
     * fremder Tenant und "nicht vorhanden" sind bewusst nicht unterscheidbar
     * (beides 404).
     */
    private function findReservation(string $id, User $user): ?Reservation
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return null;
        }

        try {
            $uuid = Uuid::fromString($id);
        } catch (\InvalidArgumentException) {
            return null;
        }

        $reservation = $this->em->getRepository(Reservation::class)->find($uuid);
        if ($reservation === null
            || $reservation->getVenue()->getTenant()->getId()->toRfc4122() !== $tenant->getId()->toRfc4122()
        ) {
            return null;
        }

        return $reservation;
    }
}
