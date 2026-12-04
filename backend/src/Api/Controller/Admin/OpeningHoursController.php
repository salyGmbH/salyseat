<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Api\Security\Attribute\RequiresStaffPermission;
use App\Module\Staff\Domain\Permission\StaffPermission;
use App\Module\Audit\Application\AuditActorResolver;
use App\Module\Audit\Application\AuditLogger;
use App\Module\Audit\Application\StaffIdCheckPolicy;
use App\Module\Audit\Domain\Entity\AuditLogEntry;
use App\Module\Availability\Application\Audit\OpeningHoursAuditFormatter;
use App\Module\Availability\Domain\Entity\OpeningHours;
use App\Module\Availability\Domain\Entity\SpecialClosing;
use App\Module\Availability\Infrastructure\Persistence\DoctrineOpeningHoursRepository;
use App\Module\Availability\Infrastructure\Persistence\DoctrineSpecialClosingRepository;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

#[Route('')]
class OpeningHoursController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DoctrineOpeningHoursRepository $ohRepo,
        private readonly DoctrineSpecialClosingRepository $scRepo,
        private readonly AuditActorResolver $actorResolver,
        private readonly AuditLogger $auditLogger,
    ) {}

    /**
     * Audit-Trail für Öffnungszeiten UND Sondertage — beides unter einem
     * mandantenweiten Objekt (entity_id = Tenant-ID), damit die Einstellungsseite
     * einen gemeinsamen Verlauf zeigen kann. Die Mitarbeiter-Nummer kommt per
     * Query-String, weil der PUT-Body eine Liste der Wochentage ist.
     */
    private function audit(Tenant $tenant, User $user, Request $request, string $action, array $changes): void
    {
        $this->auditLogger->record(
            StaffIdCheckPolicy::OPENING_HOURS_SAVE,
            $tenant,
            AuditLogEntry::ENTITY_OPENING_HOURS,
            $tenant->getId(),
            $action,
            $this->actorResolver->resolveFromRequest($user, $tenant, $request),
            $changes,
        );
    }

    // ── Öffnungszeiten ────────────────────────────────────────────────────────

    /**
     * GET /api/v1/admin/opening-hours
     * Gibt alle 7 Wochentage zurück (legt Defaults an wenn noch keine existieren).
     */
    #[Route('/opening-hours', name: 'admin_opening_hours_get', methods: ['GET'])]
    public function getHours(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->resolveTenant($user);
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant gefunden.'], Response::HTTP_FORBIDDEN);
        }

        $existing = $this->ohRepo->findByTenant($tenant);
        $byDay    = [];
        foreach ($existing as $oh) {
            $byDay[$oh->getWeekday()] = $oh;
        }

        // Fehlende Wochentage mit Defaults auffüllen (ohne persistieren)
        $result = [];
        for ($d = 0; $d <= 6; $d++) {
            if (isset($byDay[$d])) {
                $result[] = $this->serializeHours($byDay[$d]);
            } else {
                $result[] = [
                    'weekday'    => $d,
                    'open'       => false,
                    'open_time'  => null,
                    'close_time' => null,
                    'breaks'     => [],
                ];
            }
        }

        return $this->json($result);
    }

    /**
     * PUT /api/v1/admin/opening-hours
     * Speichert alle 7 Wochentage auf einmal (Upsert).
     */
    #[Route('/opening-hours', name: 'admin_opening_hours_put', methods: ['PUT'])]
    #[RequiresStaffPermission(StaffPermission::EINSTELLUNGEN_BETRIEB)]
    public function putHours(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->resolveTenant($user);
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant gefunden.'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return $this->json(['error' => 'Ungültiges JSON.'], Response::HTTP_BAD_REQUEST);
        }

        $existing = $this->ohRepo->findByTenant($tenant);
        $byDay    = [];
        foreach ($existing as $oh) {
            $byDay[$oh->getWeekday()] = $oh;
        }
        $before = OpeningHoursAuditFormatter::snapshot($existing);

        foreach ($data as $entry) {
            $weekday = (int) ($entry['weekday'] ?? -1);
            if ($weekday < 0 || $weekday > 6) continue;

            $oh = $byDay[$weekday] ?? new OpeningHours($tenant, $weekday);

            $isOpen = (bool) ($entry['open'] ?? false);
            $oh->setOpen($isOpen);

            if ($isOpen) {
                $openTime  = trim((string) ($entry['open_time']  ?? ''));
                $closeTime = trim((string) ($entry['close_time'] ?? ''));
                if ($openTime !== '' && $closeTime !== '') {
                    try {
                        $oh->setHours($openTime, $closeTime);
                    } catch (\InvalidArgumentException $e) {
                        return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
                    }
                }

                $breaks = $entry['breaks'] ?? [];
                $oh->setBreaks(is_array($breaks) && count($breaks) > 0 ? $breaks : null);
            }

            $this->em->persist($oh);
            $byDay[$weekday] = $oh;
        }

        $this->em->flush();

        // Nur echte Änderungen protokollieren — die Seite speichert immer alle 7 Tage.
        $changes = OpeningHoursAuditFormatter::diff($before, OpeningHoursAuditFormatter::snapshot(array_values($byDay)));
        if ($changes !== []) {
            $this->audit($tenant, $user, $request, 'updated', $changes);
        }

        return $this->json(['ok' => true]);
    }

    // ── Sondertage ────────────────────────────────────────────────────────────

    /**
     * GET /api/v1/admin/special-closings
     */
    #[Route('/special-closings', name: 'admin_special_closings_list', methods: ['GET'])]
    public function listClosings(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->resolveTenant($user);
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant gefunden.'], Response::HTTP_FORBIDDEN);
        }

        return $this->json(
            array_map($this->serializeClosing(...), $this->scRepo->findByTenant($tenant))
        );
    }

    /**
     * POST /api/v1/admin/special-closings
     */
    #[Route('/special-closings', name: 'admin_special_closings_create', methods: ['POST'])]
    #[RequiresStaffPermission(StaffPermission::EINSTELLUNGEN_BETRIEB)]
    public function createClosing(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->resolveTenant($user);
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant gefunden.'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true) ?? [];

        try {
            $dateFrom = new \DateTimeImmutable((string) ($data['date_from'] ?? ''));
            $dateTo   = new \DateTimeImmutable((string) ($data['date_to']   ?? ''));
        } catch (\Exception) {
            return $this->json(['error' => 'Ungültiges Datum.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $fullDay = (bool) ($data['full_day'] ?? true);

        try {
            $sc = new SpecialClosing(
                tenant:   $tenant,
                dateFrom: $dateFrom,
                dateTo:   $dateTo,
                reason:   ($data['reason'] ?? '') !== '' ? trim((string) $data['reason']) : null,
                fullDay:  $fullDay,
            );
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!$fullDay) {
            $openTime  = trim((string) ($data['open_time']  ?? ''));
            $closeTime = trim((string) ($data['close_time'] ?? ''));
            if ($openTime !== '' && $closeTime !== '') {
                $sc->setCustomHours($openTime, $closeTime);
            }
        }

        $this->scRepo->save($sc);
        $this->audit($tenant, $user, $request, 'special_closing_created', OpeningHoursAuditFormatter::closing($sc, false));

        return $this->json($this->serializeClosing($sc), Response::HTTP_CREATED);
    }

    /**
     * DELETE /api/v1/admin/special-closings/{closingId}
     */
    #[Route('/special-closings/{closingId}', name: 'admin_special_closings_delete', methods: ['DELETE'])]
    #[RequiresStaffPermission(StaffPermission::EINSTELLUNGEN_BETRIEB)]
    public function deleteClosing(string $closingId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->resolveTenant($user);
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant gefunden.'], Response::HTTP_FORBIDDEN);
        }

        $sc = $this->scRepo->findById(Uuid::fromString($closingId));
        if ($sc === null || $sc->getTenant()->getId()->toRfc4122() !== $tenant->getId()->toRfc4122()) {
            return $this->json(['error' => 'Eintrag nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        // Vor dem Löschen formatieren — danach ist die Entity detached.
        $changes = OpeningHoursAuditFormatter::closing($sc, true);
        $this->scRepo->delete($sc);
        $this->audit($tenant, $user, $request, 'special_closing_deleted', $changes);

        return $this->json(['ok' => true]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function resolveTenant(User $user): ?Tenant
    {
        return $user->getTenant();
    }

    private function serializeHours(OpeningHours $oh): array
    {
        return [
            'weekday'    => $oh->getWeekday(),
            'open'       => $oh->isOpen(),
            'open_time'  => $oh->getOpenTime(),
            'close_time' => $oh->getCloseTime(),
            'breaks'     => $oh->getBreaks() ?? [],
        ];
    }

    private function serializeClosing(SpecialClosing $sc): array
    {
        return [
            'id'         => $sc->getId()->toRfc4122(),
            'date_from'  => $sc->getDateFrom()->format('Y-m-d'),
            'date_to'    => $sc->getDateTo()->format('Y-m-d'),
            'reason'     => $sc->getReason(),
            'full_day'   => $sc->isFullDay(),
            'open_time'  => $sc->getOpenTime(),
            'close_time' => $sc->getCloseTime(),
        ];
    }
}
