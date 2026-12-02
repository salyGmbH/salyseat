<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Module\Audit\Application\Dto\AuditLogEntryDto;
use App\Module\Audit\Domain\Repository\AuditLogRepositoryInterface;
use App\Module\User\Domain\Entity\User;
use App\Module\Venue\Domain\Entity\Venue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

#[Route('/audit-log')]
class AuditLogController extends AbstractController
{
    /** Erlaubte entity_type-Werte — verhindert beliebige Strings im Query. */
    private const ENTITY_TYPES = ['reservation', 'voucher', 'packages', 'opening_hours', 'shift_plan'];

    /** Mandantenweite Objekte — ohne entity_id wird die Tenant-ID verwendet. */
    private const TENANT_LEVEL_TYPES = ['packages', 'opening_hours', 'shift_plan'];

    public function __construct(
        private readonly AuditLogRepositoryInterface $repo,
        private readonly EntityManagerInterface $em,
    ) {}

    #[Route('', name: 'admin_audit_log_list', methods: ['GET'])]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant zugewiesen.'], Response::HTTP_FORBIDDEN);
        }

        $entityType = $request->query->get('entity_type');
        if ($entityType !== null && !in_array($entityType, self::ENTITY_TYPES, true)) {
            return $this->json(['error' => 'Unbekannter entity_type.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $venueId = $request->query->get('venue_id');
        if ($venueId !== null) {
            // Tenant-Isolation: Venue muss zum Tenant des Admins gehören.
            $venue = Uuid::isValid($venueId) ? $this->em->getRepository(Venue::class)->find($venueId) : null;
            if ($venue === null || $venue->getTenant() !== $tenant) {
                return $this->json(['error' => 'Venue nicht gefunden.'], Response::HTTP_NOT_FOUND);
            }
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->query->get('reservation_date', ''));
            if ($day === false) {
                return $this->json(['error' => 'reservation_date (YYYY-MM-DD) ist erforderlich.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            return $this->json(['entries' => $this->repo->findForReservationsOnDay($tenant, $venue->getId(), $day)]);
        }

        $entityId = $request->query->get('entity_id');
        if ($entityId === null && in_array($entityType, self::TENANT_LEVEL_TYPES, true)) {
            // Optional: nur Änderungen mit Bezug auf diesen Zeitraum (z. B. angezeigte Woche).
            $sFrom = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->query->get('subject_from', ''));
            $sTo   = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->query->get('subject_to', ''));
            $entries = $this->repo->findForEntity(
                $tenant, $entityType, $tenant->getId(), 100,
                $sFrom ?: null, $sTo ?: null,
            );

            return $this->json(['entries' => array_map(AuditLogEntryDto::toArray(...), $entries)]);
        }
        if ($entityId !== null) {
            if ($entityType === null || !Uuid::isValid($entityId)) {
                return $this->json(['error' => 'entity_type und gültige entity_id sind erforderlich.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $entries = $this->repo->findForEntity($tenant, $entityType, Uuid::fromString($entityId));

            return $this->json(['entries' => array_map(AuditLogEntryDto::toArray(...), $entries)]);
        }

        try {
            $from = new \DateTimeImmutable((string) $request->query->get('date_from', 'today'));
            $to   = (new \DateTimeImmutable((string) $request->query->get('date_to', $from->format('Y-m-d'))))->modify('+1 day');
        } catch (\Exception) {
            return $this->json(['error' => 'Ungültiges Datum.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $from = $from->setTime(0, 0);
        $to   = $to->setTime(0, 0);
        if ($to <= $from || $from->diff($to)->days > 31) {
            return $this->json(['error' => 'Zeitraum ungültig (max. 31 Tage).'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $employeeNumber = $request->query->get('employee_number');
        $entries = $this->repo->findForTenant(
            tenant:         $tenant,
            from:           $from,
            to:             $to,
            employeeNumber: $employeeNumber !== null && (int) $employeeNumber > 0 ? (int) $employeeNumber : null,
            entityType:     $entityType,
            limit:          (int) $request->query->get('limit', 200),
        );

        return $this->json(['entries' => array_map(AuditLogEntryDto::toArray(...), $entries)]);
    }
}
