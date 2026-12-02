<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Reservation\Domain\Entity\WaitlistEntry;
use App\Module\Reservation\Domain\Entity\WaitlistStatus;
use App\Module\Reservation\Domain\Repository\ReservationRepositoryInterface;
use App\Module\Reservation\Infrastructure\Persistence\DoctrineWaitlistEntryRepository;
use App\Module\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

#[Route('/waitlist')]
class WaitlistController extends AbstractController
{
    public function __construct(
        private readonly DoctrineWaitlistEntryRepository $repo,
        private readonly ReservationRepositoryInterface  $reservationRepo,
        private readonly EntityManagerInterface          $em,
    ) {}

    // ── Liste ─────────────────────────────────────────────────────────────────

    #[Route('', name: 'admin_waitlist_list', methods: ['GET'])]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['entries' => [], 'total' => 0, 'limit' => 100, 'offset' => 0]);
        }

        $status  = $request->query->get('status');
        $limit   = max(1, min(500, (int) $request->query->get('limit', 100)));
        $offset  = max(0, (int) $request->query->get('offset', 0));
        $venueId = null;
        $venueIdParam = $request->query->get('venue_id');
        if ($venueIdParam !== null && $venueIdParam !== '') {
            try {
                $venueId = Uuid::fromString($venueIdParam);
            } catch (\Throwable) {
                return $this->json(['error' => 'Ungültige venue_id.'], Response::HTTP_BAD_REQUEST);
            }
        }

        $tenantId = $tenant->getId();
        $entries  = $this->repo->listByTenant($tenantId, $status !== '' ? $status : null, $limit, $offset, $venueId);
        $total    = $this->repo->countByTenant($tenantId, $status !== '' ? $status : null, $venueId);

        $serialized = array_map([$this, 'serialize'], $entries);

        // Manuell (oder per Hotel-Prefill) im Raum angelegte Reservierungen OHNE
        // Tisch laufen intern nie über die Widget-Warteliste (WaitlistEntry),
        // erscheinen im Admin aber mit demselben "Warteliste"-Label wie Widget-
        // Warteliste-Einträge (s. status-colors.service.ts: Status "upcoming"
        // → Label "Warteliste"). Damit das globale Warteliste-Panel wirklich
        // ALLE offenen "braucht noch einen Tisch"-Fälle zeigt (nicht nur die
        // aus dem Buchungswidget), werden sie hier nur für den tenant-weiten
        // Aufruf (kein venue_id-Filter, siehe include_reservations-Flag im
        // Frontend) zusätzlich eingemischt — beim raumgebundenen Aufruf
        // (loadWaitlistEntries) würden sie sonst doppelt auftauchen, weil die
        // Raumseite dieselben Reservierungen bereits regulär geladen hat.
        if ($request->query->getBoolean('include_reservations') && $venueId === null) {
            $noTableStatusFilter = $status === '' || $status === null || $status === WaitlistStatus::WAITING;
            if ($noTableStatusFilter) {
                $noTableReservations = $this->reservationRepo->findPendingWithoutTableByTenant(
                    $tenantId,
                    new \DateTimeImmutable('today'),
                    $limit,
                );
                foreach ($noTableReservations as $reservation) {
                    $serialized[] = $this->serializeReservation($reservation);
                }
                usort($serialized, static fn (array $a, array $b) => $a['requested_at'] <=> $b['requested_at']);
                $total += count($noTableReservations);
            }
        }

        return $this->json([
            'entries' => $serialized,
            'total'   => $total,
            'limit'   => $limit,
            'offset'  => $offset,
        ]);
    }

    // ── Status ändern ────────────────────────────────────────────────────────

    #[Route('/{id}/status', name: 'admin_waitlist_status', methods: ['PATCH'])]
    public function updateStatus(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant.'], Response::HTTP_FORBIDDEN);
        }

        try {
            $uuid = Uuid::fromString($id);
        } catch (\Throwable) {
            return $this->json(['error' => 'Ungültige ID.'], Response::HTTP_BAD_REQUEST);
        }

        $entry = $this->repo->findById($uuid);
        if ($entry === null || $entry->getTenant()->getId()->toRfc4122() !== $tenant->getId()->toRfc4122()) {
            return $this->json(['error' => 'Warteliste-Eintrag nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $data   = json_decode($request->getContent(), true) ?? [];
        $status = $data['status'] ?? null;

        $allowed = [WaitlistStatus::NOTIFIED, WaitlistStatus::CONVERTED, WaitlistStatus::CANCELLED];
        if (!in_array($status, $allowed, true)) {
            return $this->json(['error' => 'Ungültiger Status.'], Response::HTTP_BAD_REQUEST);
        }

        match ($status) {
            WaitlistStatus::NOTIFIED  => $entry->markNotified(),
            WaitlistStatus::CONVERTED => $entry->markConverted(),
            WaitlistStatus::CANCELLED => $entry->markCancelled(),
        };

        $this->em->flush();

        return $this->json(['ok' => true, 'entry' => $this->serialize($entry)]);
    }

    // ── Serializer ────────────────────────────────────────────────────────────

    private function serialize(WaitlistEntry $e): array
    {
        return [
            'id'           => $e->getId()->toRfc4122(),
            'status'       => $e->getStatus(),
            'venue_id'     => $e->getVenue()->getId()->toRfc4122(),
            'venue_name'   => $e->getVenue()->getName(),
            'guest_first_name' => $e->getGuestFirstName(),
            'guest_name'   => $e->getGuestName(),
            'guest_email'  => $e->getGuestEmail(),
            'guest_phone'  => $e->getGuestPhone(),
            'notes'        => $e->getNotes(),
            'party_size'   => $e->getPartySize(),
            'requested_at' => $e->getRequestedAt()->format(\DateTimeInterface::ATOM),
            'created_at'   => $e->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'source'       => 'widget',
            'reservation_id' => null,
        ];
    }

    /**
     * Serialisiert eine tischlose Reservierung im selben Format wie einen
     * WaitlistEntry, damit Frontend beide Quellen in einer Liste zeigen kann.
     * `id` bleibt die Reservierungs-ID (für den "Springen"-Link reicht das),
     * `source`/`reservation_id` markieren die Herkunft, damit das Frontend
     * z. B. keinen Status-Wechsel (notify/cancel) anbietet, der hier nicht
     * unterstützt wird.
     */
    private function serializeReservation(Reservation $r): array
    {
        return [
            'id'           => $r->getId()->toRfc4122(),
            'status'       => WaitlistStatus::WAITING,
            'venue_id'     => $r->getVenue()->getId()->toRfc4122(),
            'venue_name'   => $r->getVenue()->getName(),
            'guest_first_name' => $r->getGuestFirstName(),
            'guest_name'   => $r->getGuestName(),
            'guest_email'  => $r->getGuestEmail(),
            'guest_phone'  => $r->getGuestPhone(),
            'notes'        => $r->getGuestNotes(),
            'party_size'   => $r->getPartySize(),
            'requested_at' => $r->getStartsAt()->format(\DateTimeInterface::ATOM),
            'created_at'   => $r->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'source'       => 'reservation',
            'reservation_id' => $r->getId()->toRfc4122(),
        ];
    }
}
