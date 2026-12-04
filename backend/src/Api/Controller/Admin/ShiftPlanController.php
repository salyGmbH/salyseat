<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Module\Staff\Domain\Permission\StaffPermission;
use App\Api\Security\Attribute\RequiresStaffPermission;
use App\Api\Security\Attribute\RequiresAddon;
use App\Messenger\Message\SendShiftPlanPdf;
use App\Module\Audit\Application\AuditActorResolver;
use App\Module\Audit\Application\AuditLogger;
use App\Module\Audit\Application\StaffIdCheckPolicy;
use App\Module\Audit\Domain\Entity\AuditLogEntry;
use App\Module\Shift\Application\Audit\ShiftAuditFormatter;
use App\Module\Shift\Application\Command\PublishShiftWeek\PublishShiftWeekCommand;
use App\Module\Shift\Application\Command\PublishShiftWeek\PublishShiftWeekHandler;
use App\Module\Shift\Application\Query\CheckShiftPlanCompliance\CheckShiftPlanComplianceHandler;
use App\Module\Shift\Application\Query\CheckShiftPlanCompliance\CheckShiftPlanComplianceQuery;
use App\Module\Shift\Application\Query\ComparePlanWithTimeClock\ComparePlanWithTimeClockHandler;
use App\Module\Shift\Application\Query\ComparePlanWithTimeClock\ComparePlanWithTimeClockQuery;
use App\Module\Shift\Application\Query\GetShiftWeekPublication\GetShiftWeekPublicationHandler;
use App\Module\Shift\Application\Query\GetShiftWeekPublication\GetShiftWeekPublicationQuery;
use App\Module\Shift\Application\ShiftDateRange;
use App\Module\Shift\Application\TimeClockEntryNotFound;
use App\Module\Shift\Application\Command\ReportForgottenClockOut\ReportForgottenClockOutCommand;
use App\Module\Shift\Application\Command\ReportForgottenClockOut\ReportForgottenClockOutHandler;
use App\Module\Shift\Application\Command\ReviewTimeClockEntry\ReviewTimeClockEntryCommand;
use App\Module\Shift\Application\Command\ReviewTimeClockEntry\ReviewTimeClockEntryHandler;
use App\Module\Shift\Domain\Repository\TimeClockEntryRepositoryInterface;
use App\Module\Shift\Application\Query\PrepareDatevExport\PrepareDatevExportHandler;
use App\Module\Shift\Application\Query\PrepareDatevExport\PrepareDatevExportQuery;
use App\Module\Shift\Domain\Datev\DatevExportSettings;
use App\Module\Shift\Domain\Datev\PayrollLine;
use App\Module\Shift\Infrastructure\Datev\DatevLodasFileWriter;
use App\Module\Shift\Infrastructure\Persistence\TimeClockLock;
use Symfony\Component\HttpFoundation\HeaderUtils;
use App\Module\Shift\Domain\Entity\ShiftAvailability;
use App\Module\Shift\Domain\Entity\ShiftEntry;
use App\Module\Shift\Domain\Entity\ShiftSettings;
use App\Module\Shift\Domain\Entity\ShiftSwapRequest;
use App\Module\Shift\Domain\Entity\ShiftTemplate;
use App\Module\Shift\Domain\Entity\TimeClockEntry;
use App\Module\Shift\Domain\WorkingTimeComplianceChecker;
use Doctrine\DBAL\Types\Types;
use Symfony\Bridge\Doctrine\Types\UuidType;
use App\Module\Shift\Domain\Entity\ShiftWage;
use App\Module\Staff\Domain\Entity\Staff;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\User\Domain\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

#[Route('/shift-plan')]
// Abo-Grenze serverseitig: Schichtplan & Zeiterfassung (Add-on "schichtplan"). Ohne Berechtigung 403 (EntitlementSubscriber).
#[RequiresAddon('schichtplan')]
class ShiftPlanController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface    $bus,
        private readonly WorkingTimeComplianceChecker $complianceChecker,
        private readonly Connection $dbal,
        private readonly LoggerInterface $logger,
        private readonly PrepareDatevExportHandler $prepareDatevExport,
        private readonly DatevLodasFileWriter $datevWriter,
        private readonly AuditActorResolver $actorResolver,
        private readonly AuditLogger $auditLogger,
        private readonly CheckShiftPlanComplianceHandler $checkCompliance,
        private readonly GetShiftWeekPublicationHandler $getPublication,
        private readonly PublishShiftWeekHandler $publishWeek,
        private readonly ComparePlanWithTimeClockHandler $comparePlanWithTimeClock,
        private readonly ReviewTimeClockEntryHandler $reviewTimeClockEntry,
        private readonly ReportForgottenClockOutHandler $reportForgottenClockOut,
        private readonly TimeClockEntryRepositoryInterface $timeClockEntries,
    ) {}

    // ═══════════════════════════════════════════════════════════════════════
    // AUDIT-TRAIL (Mitarbeiter-ID-Abfrage "Schichten bearbeiten" / "Tauschanfragen")
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Ein Verlauf pro Tenant (entity_id = Tenant-ID), wie Packages/Öffnungszeiten —
     * die Schichtplanung zeigt ihn als "Letzte Aktivität". Ob überhaupt
     * protokolliert wird, entscheidet der AuditLogger anhand der Einstellung.
     * Mitarbeiter-Nummer aus Body oder Query (Bulk-Body ist eine Liste).
     */
    /**
     * @param \DateTimeImmutable      $day   Schicht-Tag (Bezugsdatum für den Wochen-Filter)
     * @param \DateTimeImmutable|null $dayTo bei Sammelaktionen das Ende des Zeitraums
     */
    private function auditShift(
        Tenant $tenant, User $user, Request $request, string $check, string $action, array $changes,
        \DateTimeImmutable $day, ?\DateTimeImmutable $dayTo = null,
    ): void {
        $this->auditLogger->record(
            $check,
            $tenant,
            AuditLogEntry::ENTITY_SHIFT_PLAN,
            $tenant->getId(),
            $action,
            $this->actorResolver->resolveFromRequest($user, $tenant, $request),
            $changes,
            $day,
            $dayTo ?? $day,
        );
    }

    private function shiftFormatter(Tenant $tenant): ShiftAuditFormatter
    {
        $settings = $this->em->getRepository(ShiftSettings::class)->findOneBy(['tenant' => $tenant]);

        return new ShiftAuditFormatter($this->staffNameMap($tenant), $settings?->getUserShifts());
    }

    // ═══════════════════════════════════════════════════════════════════════
    // SHIFTS
    // ═══════════════════════════════════════════════════════════════════════

    /** GET /api/v1/admin/shift-plan/shifts?from=YYYY-MM-DD&to=YYYY-MM-DD */
    #[Route('/shifts', name: 'admin_shifts_list', methods: ['GET'])]
    public function listShifts(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $from = $request->query->getString('from');
        $to   = $request->query->getString('to');

        $qb = $this->em->createQueryBuilder()
            ->select('s')->from(ShiftEntry::class, 's')
            ->where('s.tenant = :tenant')
            ->setParameter('tenant', $tenant->getId(), UuidType::NAME)
            ->orderBy('s.date', 'ASC');

        if ($from !== '') {
            try {
                $qb->andWhere('s.date >= :from')
                   ->setParameter('from', new \DateTimeImmutable($from), Types::DATE_IMMUTABLE);
            } catch (\Exception) {}
        }
        if ($to !== '') {
            try {
                $qb->andWhere('s.date <= :to')
                   ->setParameter('to', new \DateTimeImmutable($to), Types::DATE_IMMUTABLE);
            } catch (\Exception) {}
        }

        return $this->json(array_map($this->serializeShift(...), $qb->getQuery()->getResult()));
    }

    /** POST /api/v1/admin/shift-plan/shifts — upsert (employee+date eindeutig) */
    #[Route('/shifts', name: 'admin_shifts_upsert', methods: ['POST'])]
    #[RequiresStaffPermission(StaffPermission::SCHICHTPLAN_BEARBEITEN)]
    public function upsertShift(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $data = json_decode($request->getContent(), true) ?? [];

        try {
            $date = new \DateTimeImmutable((string) ($data['date'] ?? ''));
        } catch (\Exception) {
            return $this->json(['error' => 'Ungültiges Datum.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $employeeId = trim((string) ($data['employee_id'] ?? ''));
        $type       = trim((string) ($data['type']        ?? ''));

        if ($employeeId === '' || $type === '') {
            return $this->json(['error' => 'employee_id und type sind erforderlich.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $employeeId = $this->knownEmployeeId($employeeId, $tenant);
        if ($employeeId === null) {
            return $this->unknownEmployee();
        }

        $startTime = ($data['start_time'] ?? '') !== '' ? (string) $data['start_time'] : null;
        $endTime   = ($data['end_time']   ?? '') !== '' ? (string) $data['end_time']   : null;
        $note      = ($data['note']       ?? '') !== '' ? (string) $data['note']       : null;

        // Upsert: bestehenden Eintrag suchen
        $shift = $this->em->getRepository(ShiftEntry::class)->findOneBy([
            'tenant'     => $tenant,
            'employeeId' => $employeeId,
            'date'       => $date,
        ]);

        // Kopieren per Drag & Drop / Schnellplanung: nur in eine FREIE Zelle. Ohne
        // diese Prüfung würde ein paralleler Eintrag am anderen Gerät still überschrieben.
        if ($shift !== null && ($data['if_absent'] ?? false) === true) {
            return $this->occupiedTarget();
        }

        $fmt    = $this->shiftFormatter($tenant);
        $before = $shift !== null ? $fmt->describe($shift) : null;

        if ($shift !== null) {
            $shift->update($type, $startTime, $endTime, $note);
        } else {
            $shift = new ShiftEntry($tenant, $employeeId, $date, $type, $startTime, $endTime, $note);
            $this->em->persist($shift);
        }

        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            // Zwei Geräte legen gleichzeitig in derselben Zelle an.
            return $this->occupiedTarget();
        }

        // Popup "Speichern" ohne Änderung → kein Eintrag.
        $after = $fmt->describe($shift);
        if ($before !== $after) {
            $this->auditShift($tenant, $user, $request, StaffIdCheckPolicy::SHIFT_EDIT,
                $before === null ? 'shift_created' : 'shift_updated',
                ['shift' => ['from' => $before, 'to' => $after]],
                $shift->getDate(),
            );
        }

        return $this->json($this->serializeShift($shift), Response::HTTP_OK);
    }

    /** POST /api/v1/admin/shift-plan/shifts/bulk — mehrere Schichten auf einmal */
    #[Route('/shifts/bulk', name: 'admin_shifts_bulk', methods: ['POST'])]
    #[RequiresStaffPermission(StaffPermission::SCHICHTPLAN_BEARBEITEN)]
    public function bulkUpsertShifts(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $items = json_decode($request->getContent(), true) ?? [];
        if (!is_array($items)) {
            return $this->json(['error' => 'Array erwartet.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $result   = [];
        $staffIds = null; // erst bei Bedarf einmal laden
        foreach ($items as $data) {
            try {
                $date = new \DateTimeImmutable((string) ($data['date'] ?? ''));
            } catch (\Exception) {
                continue;
            }

            $employeeId = trim((string) ($data['employee_id'] ?? ''));
            $type       = trim((string) ($data['type']        ?? ''));
            if ($employeeId === '' || $type === '') continue;
            // Unbekannte/fremde Mitarbeiter überspringen wie andere ungültige Zeilen —
            // z. B. Vorlage, die noch einen inzwischen gelöschten Mitarbeiter enthält.
            $employeeId = $this->knownEmployeeId($employeeId, $tenant, $staffIds ??= $this->staffIdSet($tenant));
            if ($employeeId === null) continue;

            $startTime = ($data['start_time'] ?? '') !== '' ? (string) $data['start_time'] : null;
            $endTime   = ($data['end_time']   ?? '') !== '' ? (string) $data['end_time']   : null;
            $note      = ($data['note']       ?? '') !== '' ? (string) $data['note']       : null;

            $shift = $this->em->getRepository(ShiftEntry::class)->findOneBy([
                'tenant' => $tenant, 'employeeId' => $employeeId, 'date' => $date,
            ]);

            if ($shift !== null) {
                $shift->update($type, $startTime, $endTime, $note);
            } else {
                $shift = new ShiftEntry($tenant, $employeeId, $date, $type, $startTime, $endTime, $note);
                $this->em->persist($shift);
            }
            $result[] = $shift;
        }

        $this->em->flush();

        // Ein Sammel-Eintrag statt N einzelne ("Woche kopieren" / "Vorlage anwenden").
        if ($result !== []) {
            $dates = array_map(static fn (ShiftEntry $s) => $s->getDate()->format('Y-m-d'), $result);
            sort($dates);
            $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $dates[0]);
            $to   = \DateTimeImmutable::createFromFormat('!Y-m-d', end($dates));
            $source = $request->query->getString('source');
            $this->auditShift($tenant, $user, $request, StaffIdCheckPolicy::SHIFT_EDIT,
                match ($source) {
                    'template'  => 'shifts_template_applied',
                    'copy_week' => 'shifts_week_copied',
                    default     => 'shifts_bulk',
                },
                [
                    'count'  => ['from' => null, 'to' => count($result)],
                    'period' => ['from' => null, 'to' => $from->format('d.m.') . ' – ' . $to->format('d.m.Y')],
                ],
                $from,
                $to,
            );
        }

        return $this->json(array_map($this->serializeShift(...), $result));
    }

    /** DELETE /api/v1/admin/shift-plan/shifts/{id} */
    #[Route('/shifts/{id}', name: 'admin_shifts_delete', methods: ['DELETE'])]
    #[RequiresStaffPermission(StaffPermission::SCHICHTPLAN_BEARBEITEN)]
    public function deleteShift(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $shift = $this->resolveShift($id, $tenant);
        if ($shift === null) {
            return $this->json(['error' => 'Schicht nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $description = $this->shiftFormatter($tenant)->describe($shift);
        $shiftDate   = $shift->getDate();
        $this->em->remove($shift);
        $this->em->flush();

        $this->auditShift($tenant, $user, $request, StaffIdCheckPolicy::SHIFT_EDIT, 'shift_deleted',
            ['shift' => ['from' => $description, 'to' => null]],
            $shiftDate,
        );

        return $this->json(['ok' => true]);
    }

    /** PATCH /api/v1/admin/shift-plan/shifts/{id}/employee — Mitarbeiter tauschen */
    #[Route('/shifts/{id}/employee', name: 'admin_shifts_reassign', methods: ['PATCH'])]
    #[RequiresStaffPermission(StaffPermission::SCHICHTPLAN_BEARBEITEN)]
    public function reassignShift(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $shift = $this->resolveShift($id, $tenant);
        if ($shift === null) {
            return $this->json(['error' => 'Schicht nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $data       = json_decode($request->getContent(), true) ?? [];
        $employeeId = trim((string) ($data['employee_id'] ?? ''));
        if ($employeeId === '') {
            return $this->json(['error' => 'employee_id erforderlich.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $employeeId = $this->knownEmployeeId($employeeId, $tenant);
        if ($employeeId === null) {
            return $this->unknownEmployee();
        }

        $fmt    = $this->shiftFormatter($tenant);
        $before = $fmt->describe($shift);
        $shift->setEmployeeId($employeeId);
        $this->em->flush();

        // Beim Annehmen einer Tauschanfrage ruft das Frontend dies für beide
        // Schichten auf (context=swap) — dort protokolliert schon die Anfrage
        // selbst ("Tausch angenommen"), sonst stünde der Tausch dreifach im Verlauf.
        if (($data['context'] ?? null) !== 'swap' && $before !== $fmt->describe($shift)) {
            $this->auditShift($tenant, $user, $request, StaffIdCheckPolicy::SHIFT_EDIT, 'shift_reassigned',
                ['shift' => ['from' => $before, 'to' => $fmt->describe($shift)]],
                $shift->getDate(),
            );
        }

        return $this->json($this->serializeShift($shift));
    }

    /**
     * PATCH /api/v1/admin/shift-plan/shifts/{id}/move — per Drag & Drop in eine
     * andere Zelle (Mitarbeiter und/oder Tag). Die Zielzelle muss frei sein:
     * Tauschen ist bewusst eine eigene, ausdrückliche Aktion (Tauschanfrage).
     */
    #[Route('/shifts/{id}/move', name: 'admin_shifts_move', methods: ['PATCH'])]
    #[RequiresStaffPermission(StaffPermission::SCHICHTPLAN_BEARBEITEN)]
    public function moveShift(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $shift = $this->resolveShift($id, $tenant);
        if ($shift === null) {
            return $this->json(['error' => 'Schicht nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        // Streng: createFromFormat nimmt auch "2027-3-1" oder "2027-02-30" (→ 02.03.) an.
        $rawDate = (string) ($data['date'] ?? '');
        $date    = \DateTimeImmutable::createFromFormat('!Y-m-d', $rawDate);
        if ($date === false || $date->format('Y-m-d') !== $rawDate) {
            return $this->json(['error' => 'Ungültiges Datum.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $employeeId = $this->knownEmployeeId(trim((string) ($data['employee_id'] ?? '')), $tenant);
        if ($employeeId === null) {
            return $this->unknownEmployee();
        }

        $sameCell = $employeeId === $shift->getEmployeeId() && $date->format('Y-m-d') === $shift->getDate()->format('Y-m-d');
        if ($sameCell) {
            return $this->json($this->serializeShift($shift));
        }

        $occupied = $this->em->getRepository(ShiftEntry::class)->findOneBy([
            'tenant' => $tenant, 'employeeId' => $employeeId, 'date' => $date,
        ]);
        if ($occupied !== null) {
            return $this->occupiedTarget();
        }

        $fmt     = $this->shiftFormatter($tenant);
        $before  = $fmt->describe($shift);
        $oldDate = $shift->getDate();
        $shift->moveTo($employeeId, $date);

        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            // Zwischen Prüfung und Speichern hat ein anderes Gerät die Zelle belegt.
            return $this->occupiedTarget();
        }

        $this->auditShift($tenant, $user, $request, StaffIdCheckPolicy::SHIFT_EDIT, 'shift_moved',
            ['shift' => ['from' => $before, 'to' => $fmt->describe($shift)]],
            min($oldDate, $shift->getDate()),
            max($oldDate, $shift->getDate()),
        );

        return $this->json($this->serializeShift($shift));
    }

    // ═══════════════════════════════════════════════════════════════════════
    // PRÜFUNG (Arbeitszeitgesetz, Minijob) · VERÖFFENTLICHUNG
    // ═══════════════════════════════════════════════════════════════════════

    /** GET /api/v1/admin/shift-plan/compliance?from=YYYY-MM-DD&to=YYYY-MM-DD */
    #[Route('/compliance', name: 'admin_shift_compliance', methods: ['GET'])]
    public function compliance(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        try {
            return $this->json(($this->checkCompliance)(new CheckShiftPlanComplianceQuery(
                $tenant->getId()->toRfc4122(),
                $request->query->getString('from'),
                $request->query->getString('to'),
            )));
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /** GET /api/v1/admin/shift-plan/publication?week=YYYY-MM-DD (Montag) */
    #[Route('/publication', name: 'admin_shift_publication_get', methods: ['GET'])]
    public function publication(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        try {
            return $this->json(($this->getPublication)(new GetShiftWeekPublicationQuery(
                $tenant->getId()->toRfc4122(),
                $request->query->getString('week'),
            )));
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * POST /api/v1/admin/shift-plan/publication — { week, notify }
     * Woche veröffentlichen; betroffene Mitarbeiter bekommen ihre Einsätze per Mail.
     */
    #[Route('/publication', name: 'admin_shift_publication_publish', methods: ['POST'])]
    #[RequiresStaffPermission(StaffPermission::SCHICHTPLAN_VEROEFFENTLICHEN)]
    public function publish(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $data  = json_decode($request->getContent(), true) ?? [];
        $week  = (string) ($data['week'] ?? '');
        try {
            $range = ShiftDateRange::week($week);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $actor = $this->actorResolver->resolveFromRequest($user, $tenant, $request);

        try {
            $result = ($this->publishWeek)(new PublishShiftWeekCommand(
                $tenant->getId()->toRfc4122(),
                $week,
                ($data['notify'] ?? true) !== false,
                $actor->staffName ?? $actor->userLabel,
            ));
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
        }

        if (!$result->unchanged) {
            $this->auditShift($tenant, $user, $request, StaffIdCheckPolicy::SHIFT_EDIT, 'plan_published',
                [
                    'week'     => ['from' => null, 'to' => $result->weekLabel],
                    'notified' => ['from' => null, 'to' => count($result->notified)],
                ],
                $range->from,
                $range->to,
            );
        }

        return $this->json([
            'first'    => $result->firstPublication,
            'unchanged' => $result->unchanged,
            'notified' => $result->notified,
            'skipped'  => $result->skipped,
            'status'   => ($this->getPublication)(new GetShiftWeekPublicationQuery($tenant->getId()->toRfc4122(), $week)),
        ]);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // AVAILABILITY
    // ═══════════════════════════════════════════════════════════════════════

    /** GET /api/v1/admin/shift-plan/availability */
    #[Route('/availability', name: 'admin_shift_avail_list', methods: ['GET'])]
    public function listAvailability(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $list = $this->em->getRepository(ShiftAvailability::class)->findBy(['tenant' => $tenant]);
        return $this->json(array_map($this->serializeAvail(...), $list));
    }

    /** PUT /api/v1/admin/shift-plan/availability — upsert */
    #[Route('/availability', name: 'admin_shift_avail_upsert', methods: ['PUT'])]
    #[RequiresStaffPermission(StaffPermission::SCHICHTPLAN_BEARBEITEN)]
    public function upsertAvailability(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $data       = json_decode($request->getContent(), true) ?? [];
        $employeeId = trim((string) ($data['employee_id'] ?? ''));
        $weekday    = isset($data['weekday']) ? (int) $data['weekday'] : -1;
        $type       = trim((string) ($data['type'] ?? ''));

        if ($employeeId === '' || $weekday < 0 || $weekday > 6 || $type === '') {
            return $this->json(['error' => 'employee_id, weekday (0-6) und type erforderlich.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $employeeId = $this->knownEmployeeId($employeeId, $tenant);
        if ($employeeId === null) {
            return $this->unknownEmployee();
        }

        $avail = $this->em->getRepository(ShiftAvailability::class)->findOneBy([
            'tenant' => $tenant, 'employeeId' => $employeeId, 'weekday' => $weekday,
        ]);

        if ($avail !== null) {
            $avail->setType($type);
        } else {
            $avail = new ShiftAvailability($tenant, $employeeId, $weekday, $type);
            $this->em->persist($avail);
        }

        $this->em->flush();
        return $this->json($this->serializeAvail($avail));
    }

    /** DELETE /api/v1/admin/shift-plan/availability/{employeeId}/{weekday} */
    #[Route('/availability/{employeeId}/{weekday}', name: 'admin_shift_avail_delete', methods: ['DELETE'])]
    #[RequiresStaffPermission(StaffPermission::SCHICHTPLAN_BEARBEITEN)]
    public function deleteAvailability(string $employeeId, int $weekday, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $avail = $this->em->getRepository(ShiftAvailability::class)->findOneBy([
            'tenant' => $tenant, 'employeeId' => $employeeId, 'weekday' => $weekday,
        ]);

        if ($avail !== null) {
            $this->em->remove($avail);
            $this->em->flush();
        }

        return $this->json(['ok' => true]);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // TEMPLATES
    // ═══════════════════════════════════════════════════════════════════════

    /** GET /api/v1/admin/shift-plan/templates */
    #[Route('/templates', name: 'admin_shift_templates_list', methods: ['GET'])]
    public function listTemplates(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $list = $this->em->getRepository(ShiftTemplate::class)->findBy(
            ['tenant' => $tenant],
            ['createdAt' => 'ASC'],
        );
        return $this->json(array_map($this->serializeTemplate(...), $list));
    }

    /** POST /api/v1/admin/shift-plan/templates */
    #[Route('/templates', name: 'admin_shift_templates_create', methods: ['POST'])]
    #[RequiresStaffPermission(StaffPermission::SCHICHTPLAN_BEARBEITEN)]
    public function createTemplate(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $data    = json_decode($request->getContent(), true) ?? [];
        $name    = trim((string) ($data['name']    ?? ''));
        $entries = $data['entries'] ?? [];

        if ($name === '') {
            return $this->json(['error' => 'Name erforderlich.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $tpl = new ShiftTemplate($tenant, $name, is_array($entries) ? $entries : []);
        $this->em->persist($tpl);
        $this->em->flush();

        return $this->json($this->serializeTemplate($tpl), Response::HTTP_CREATED);
    }

    /** DELETE /api/v1/admin/shift-plan/templates/{id} */
    #[Route('/templates/{id}', name: 'admin_shift_templates_delete', methods: ['DELETE'])]
    #[RequiresStaffPermission(StaffPermission::SCHICHTPLAN_BEARBEITEN)]
    public function deleteTemplate(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        try { $uuid = Uuid::fromString($id); } catch (\Throwable) {
            return $this->json(['error' => 'Ungültige ID.'], Response::HTTP_BAD_REQUEST);
        }

        $tpl = $this->em->getRepository(ShiftTemplate::class)->find($uuid);
        if ($tpl === null || $tpl->getTenant()->getId()->toRfc4122() !== $tenant->getId()->toRfc4122()) {
            return $this->json(['error' => 'Vorlage nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $this->em->remove($tpl);
        $this->em->flush();
        return $this->json(['ok' => true]);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // SETTINGS
    // ═══════════════════════════════════════════════════════════════════════

    /** GET /api/v1/admin/shift-plan/settings */
    #[Route('/settings', name: 'admin_shift_settings_get', methods: ['GET'])]
    public function getSettings(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $s = $this->findOrCreateSettings($tenant);
        return $this->json($this->serializeSettings($s));
    }

    /** PUT /api/v1/admin/shift-plan/settings */
    #[Route('/settings', name: 'admin_shift_settings_put', methods: ['PUT'])]
    #[RequiresStaffPermission(StaffPermission::SCHICHTPLAN_BEARBEITEN)]
    public function saveSettings(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $data = json_decode($request->getContent(), true) ?? [];
        $s    = $this->findOrCreateSettings($tenant);

        if (isset($data['overtime_limit'])) {
            $s->setOvertimeLimit((int) $data['overtime_limit']);
        }
        if (isset($data['min_staff']) && is_array($data['min_staff'])) {
            $s->setMinStaff(array_map('intval', $data['min_staff']));
        }
        if (array_key_exists('shift_times', $data)) {
            $s->setShiftTimes(is_array($data['shift_times']) ? $data['shift_times'] : null);
        }
        if (array_key_exists('user_shifts', $data)) {
            $s->setUserShifts(is_array($data['user_shifts']) ? $data['user_shifts'] : null);
        }
        if (isset($data['guests_per_staff_per_hour'])) {
            $s->setGuestsPerStaffPerHour((int) $data['guests_per_staff_per_hour']);
        }
        if (isset($data['break_gap_threshold_minutes'])) {
            $s->setBreakGapThresholdMinutes((int) $data['break_gap_threshold_minutes']);
        }
        if (isset($data['auto_close_after_minutes'])) {
            $s->setAutoCloseAfterMinutes((int) $data['auto_close_after_minutes']);
        }

        $this->em->flush();
        return $this->json($this->serializeSettings($s));
    }

    // ═══════════════════════════════════════════════════════════════════════
    // WAGES
    // ═══════════════════════════════════════════════════════════════════════

    /** GET /api/v1/admin/shift-plan/wages */
    #[Route('/wages', name: 'admin_shift_wages_list', methods: ['GET'])]
    public function listWages(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $list = $this->em->getRepository(ShiftWage::class)->findBy(['tenant' => $tenant]);
        return $this->json(array_map($this->serializeWage(...), $list));
    }

    /** PUT /api/v1/admin/shift-plan/wages/{employeeId} */
    #[Route('/wages/{employeeId}', name: 'admin_shift_wages_upsert', methods: ['PUT'])]
    #[RequiresStaffPermission(StaffPermission::SCHICHTPLAN_BEARBEITEN)]
    public function upsertWage(string $employeeId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $employeeId = $this->knownEmployeeId($employeeId, $tenant);
        if ($employeeId === null) {
            return $this->unknownEmployee();
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $rate = isset($data['hourly_rate']) ? (float) $data['hourly_rate'] : null;

        if ($rate === null || $rate < 0) {
            return $this->json(['error' => 'hourly_rate erforderlich.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $wage = $this->em->getRepository(ShiftWage::class)->findOneBy([
            'tenant' => $tenant, 'employeeId' => $employeeId,
        ]);
        // Fehlt "minijob" (ältere Aufrufer), bleibt das bisherige Kennzeichen erhalten.
        $minijob = array_key_exists('minijob', $data) ? (bool) $data['minijob'] : ($wage?->isMinijob() ?? false);

        if ($wage !== null) {
            $wage->setHourlyRate($rate);
            $wage->setMinijob($minijob);
        } else {
            $wage = new ShiftWage($tenant, $employeeId, $rate, $minijob);
            $this->em->persist($wage);
        }

        if ($wage->isEmpty()) {
            $this->em->remove($wage);
            $this->em->flush();
            return $this->json(['ok' => true]);
        }

        $this->em->flush();
        return $this->json($this->serializeWage($wage));
    }

    // ═══════════════════════════════════════════════════════════════════════
    // TIME CLOCK (Stempeluhr)
    // ═══════════════════════════════════════════════════════════════════════

    /** POST /api/v1/admin/shift-plan/time-clock/check-in — { employee_id } */
    #[Route('/time-clock/check-in', name: 'admin_time_clock_check_in', methods: ['POST'])]
    public function checkIn(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $data       = json_decode($request->getContent(), true) ?? [];
        $employeeId = trim((string) ($data['employee_id'] ?? ''));

        $staff = $this->resolveStaff($employeeId, $tenant);
        if ($staff === null) {
            return $this->json(['error' => 'Mitarbeiter nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }
        if (!$staff->isActive()) {
            return $this->json(['error' => 'Mitarbeiter ist nicht aktiv.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Named Lock NUR für diesen einen Mitarbeiter (Hash aus Tenant+Mitarbeiter-ID) —
        // andere Mitarbeiter sind davon nicht betroffen und können parallel ein-/auschecken.
        // Verhindert lediglich, dass zwei parallele Requests für DENSELBEN Mitarbeiter
        // (z. B. Doppelklick bei langsamer Verbindung, oder zwei Geräte) sich zwischen
        // "offenen Eintrag prüfen" und "neuen Eintrag anlegen" überholen.
        // MySQL GET_LOCK() erlaubt max. 64 Zeichen — zwei volle UUIDs passen nicht rein,
        // daher gehasht.
        $lockName     = TimeClockLock::nameFor($tenant->getId()->toRfc4122(), $employeeId);
        $lockAcquired = (int) $this->dbal->fetchOne('SELECT GET_LOCK(?, ?)', [$lockName, 5]);
        if ($lockAcquired !== 1) {
            $this->logger->error('Konnte Zeiterfassungs-Lock nicht erhalten (Timeout)', [
                'tenant_id'   => $tenant->getId()->toRfc4122(),
                'employee_id' => $employeeId,
                'action'      => 'check_in',
            ]);
            return $this->json(['error' => 'Die Zeiterfassung ist gerade stark ausgelastet. Bitte versuche es in einem Moment erneut.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        try {
            $open = $this->em->getRepository(TimeClockEntry::class)->findOneBy([
                'tenant' => $tenant, 'employeeId' => $employeeId, 'clockOutAt' => null,
            ]);
            if ($open !== null) {
                return $this->json(['error' => 'Bereits eingecheckt.'], Response::HTTP_CONFLICT);
            }

            $entry = new TimeClockEntry($tenant, $employeeId, new \DateTimeImmutable());
            $this->em->persist($entry);
            $this->em->flush();
        } finally {
            $this->dbal->executeStatement('SELECT RELEASE_LOCK(?)', [$lockName]);
        }

        $violations = $this->complianceChecker->check(
            0,
            $entry->getClockInAt(),
            $this->previousClockOutAt($tenant, $employeeId, $entry->getClockInAt()),
            $this->findOrCreateSettings($tenant)->getBreakGapThresholdMinutes(),
        );

        // Vergessenes Ausstempeln (letzte 14 Tage, noch unbeantwortet)? Dann fragt das
        // Kiosk gleich nach der tatsächlichen Zeit (POST /time-clock/entries/{id}/report-clock-out).
        // Älteres klärt die Leitung in der Prüfung — nach Wochen erinnert sich niemand genau.
        $previous = $this->timeClockEntries->findLatestAwaitingSelfReport($tenant->getId(), $employeeId, $entry->getClockInAt()->modify('-14 days'));
        $askFor   = $previous !== null ? $this->serializeTimeClockEntry($previous, $staff->getName()) : null;

        return $this->json(
            $this->serializeTimeClockEntry($entry, $staff->getName(), $violations) + ['previous_needs_review' => $askFor],
            Response::HTTP_CREATED,
        );
    }

    /** POST /api/v1/admin/shift-plan/time-clock/check-out — { employee_id, note? } */
    #[Route('/time-clock/check-out', name: 'admin_time_clock_check_out', methods: ['POST'])]
    public function checkOut(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $data       = json_decode($request->getContent(), true) ?? [];
        $employeeId = trim((string) ($data['employee_id'] ?? ''));
        $note       = trim((string) ($data['note'] ?? ''));

        $staff = $this->resolveStaff($employeeId, $tenant);
        if ($staff === null) {
            return $this->json(['error' => 'Mitarbeiter nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        // Gleicher Lock-Namensraum wie in checkIn() — nur für diesen einen Mitarbeiter,
        // andere Mitarbeiter checken unabhängig davon parallel ein/aus (s. Kommentar dort).
        $lockName     = TimeClockLock::nameFor($tenant->getId()->toRfc4122(), $employeeId);
        $lockAcquired = (int) $this->dbal->fetchOne('SELECT GET_LOCK(?, ?)', [$lockName, 5]);
        if ($lockAcquired !== 1) {
            $this->logger->error('Konnte Zeiterfassungs-Lock nicht erhalten (Timeout)', [
                'tenant_id'   => $tenant->getId()->toRfc4122(),
                'employee_id' => $employeeId,
                'action'      => 'check_out',
            ]);
            return $this->json(['error' => 'Die Zeiterfassung ist gerade stark ausgelastet. Bitte versuche es in einem Moment erneut.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        try {
            $open = $this->em->getRepository(TimeClockEntry::class)->findOneBy([
                'tenant' => $tenant, 'employeeId' => $employeeId, 'clockOutAt' => null,
            ]);
            if ($open === null) {
                return $this->json(['error' => 'Nicht eingecheckt.'], Response::HTTP_CONFLICT);
            }

            try {
                $open->clockOut(new \DateTimeImmutable(), $note !== '' ? $note : null);
            } catch (\DomainException $e) {
                // z. B. noch in laufender Pause — s. TimeClockEntry::clockOut().
                return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
            }
            $this->em->flush();
        } finally {
            $this->dbal->executeStatement('SELECT RELEASE_LOCK(?)', [$lockName]);
        }

        $violations = $this->complianceChecker->check(
            $this->durationMinutes($open),
            $open->getClockInAt(),
            $this->previousClockOutAt($tenant, $employeeId, $open->getClockInAt()),
            $this->findOrCreateSettings($tenant)->getBreakGapThresholdMinutes(),
            $open->pauseMinutes(),
        );

        return $this->json($this->serializeTimeClockEntry($open, $staff->getName(), $violations));
    }

    /** POST /api/v1/admin/shift-plan/time-clock/pause-start — { employee_id } */
    #[Route('/time-clock/pause-start', name: 'admin_time_clock_pause_start', methods: ['POST'])]
    public function pauseStart(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->togglePause($request, $user, start: true);
    }

    /** POST /api/v1/admin/shift-plan/time-clock/pause-end — { employee_id } */
    #[Route('/time-clock/pause-end', name: 'admin_time_clock_pause_end', methods: ['POST'])]
    public function pauseEnd(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->togglePause($request, $user, start: false);
    }

    /**
     * Gemeinsame Logik für Pause-Start/-Ende — beide ändern denselben offenen
     * TimeClockEntry, brauchen also denselben Lock-Schutz wie checkIn/checkOut.
     */
    private function togglePause(Request $request, User $user, bool $start): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $data       = json_decode($request->getContent(), true) ?? [];
        $employeeId = trim((string) ($data['employee_id'] ?? ''));

        $staff = $this->resolveStaff($employeeId, $tenant);
        if ($staff === null) {
            return $this->json(['error' => 'Mitarbeiter nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        // Gleicher Lock-Namensraum wie checkIn()/checkOut() — nur für diesen einen
        // Mitarbeiter, andere Mitarbeiter sind unabhängig davon.
        $lockName     = TimeClockLock::nameFor($tenant->getId()->toRfc4122(), $employeeId);
        $lockAcquired = (int) $this->dbal->fetchOne('SELECT GET_LOCK(?, ?)', [$lockName, 5]);
        if ($lockAcquired !== 1) {
            $this->logger->error('Konnte Zeiterfassungs-Lock nicht erhalten (Timeout)', [
                'tenant_id'   => $tenant->getId()->toRfc4122(),
                'employee_id' => $employeeId,
                'action'      => $start ? 'pause_start' : 'pause_end',
            ]);
            return $this->json(['error' => 'Die Zeiterfassung ist gerade stark ausgelastet. Bitte versuche es in einem Moment erneut.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        try {
            $open = $this->em->getRepository(TimeClockEntry::class)->findOneBy([
                'tenant' => $tenant, 'employeeId' => $employeeId, 'clockOutAt' => null,
            ]);
            if ($open === null) {
                return $this->json(['error' => 'Nicht eingecheckt.'], Response::HTTP_CONFLICT);
            }

            try {
                $start ? $open->startPause(new \DateTimeImmutable()) : $open->endPause(new \DateTimeImmutable());
            } catch (\DomainException $e) {
                return $this->json(['error' => $e->getMessage()], Response::HTTP_CONFLICT);
            }
            $this->em->flush();
        } finally {
            $this->dbal->executeStatement('SELECT RELEASE_LOCK(?)', [$lockName]);
        }

        $violations = $this->complianceChecker->check(
            $this->durationMinutes($open),
            $open->getClockInAt(),
            $this->previousClockOutAt($tenant, $employeeId, $open->getClockInAt()),
            $this->findOrCreateSettings($tenant)->getBreakGapThresholdMinutes(),
            $open->pauseMinutes(),
        );

        return $this->json($this->serializeTimeClockEntry($open, $staff->getName(), $violations));
    }

    /**
     * GET /api/v1/admin/shift-plan/time-clock/live — aktuell eingecheckte Mitarbeiter
     *
     * `employeeNumber` identifiziert die aufrufende Person (dieselbe Mitarbeiter-
     * Nummer-Abfrage wie beim Stempeln). Ohne gültige Rolle "alle sehen" wird
     * serverseitig auf die eigenen Einträge gefiltert — die tatsächliche Rolle
     * kommt dabei IMMER aus der DB, nie aus einem Client-Feld, s. canSeeAllTimeClock().
     */
    #[Route('/time-clock/live', name: 'admin_time_clock_live', methods: ['GET'])]
    public function timeClockLive(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $viewer = $this->findViewerByNumber($tenant, (int) $request->query->get('employeeNumber', 0));
        if ($viewer === null) {
            // Nicht identifiziert — fail-closed, keine Daten statt versehentlich alles zu zeigen.
            return $this->json([]);
        }

        $criteria = ['tenant' => $tenant, 'clockOutAt' => null];
        if (!$this->canSeeAllTimeClock($tenant, $viewer)) {
            $criteria['employeeId'] = $viewer->getId()->toRfc4122();
        }

        $entries = $this->em->getRepository(TimeClockEntry::class)->findBy($criteria, ['clockInAt' => 'ASC']);

        $names          = $this->staffNameMap($tenant);
        $breakThreshold = $this->findOrCreateSettings($tenant)->getBreakGapThresholdMinutes();

        return $this->json(array_map(
            fn(TimeClockEntry $e) => $this->serializeTimeClockEntry(
                $e,
                $names[$e->getEmployeeId()] ?? '—',
                $this->complianceChecker->check(
                    $this->durationMinutes($e),
                    $e->getClockInAt(),
                    $this->previousClockOutAt($tenant, $e->getEmployeeId(), $e->getClockInAt()),
                    $breakThreshold,
                    $e->pauseMinutes(),
                ),
            ),
            $entries,
        ));
    }

    /** GET /api/v1/admin/shift-plan/time-clock/report?from=YYYY-MM-DD&to=YYYY-MM-DD&employeeNumber=… */
    #[Route('/time-clock/report', name: 'admin_time_clock_report', methods: ['GET'])]
    public function timeClockReport(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $viewer = $this->findViewerByNumber($tenant, (int) $request->query->get('employeeNumber', 0));
        if ($viewer === null) {
            return $this->json(['entries' => [], 'summary' => []]);
        }

        $from = $request->query->getString('from');
        $to   = $request->query->getString('to');

        $qb = $this->em->createQueryBuilder()
            ->select('e')->from(TimeClockEntry::class, 'e')
            ->where('e.tenant = :tenant')
            ->andWhere('e.deletedAt IS NULL') // gelöschte Fehlstempelungen zählen nicht (s. deleted_entries)
            ->setParameter('tenant', $tenant->getId(), UuidType::NAME)
            ->orderBy('e.clockInAt', 'ASC');

        if (!$this->canSeeAllTimeClock($tenant, $viewer)) {
            $qb->andWhere('e.employeeId = :employeeId')
               ->setParameter('employeeId', $viewer->getId()->toRfc4122());
        }

        if ($from !== '') {
            try {
                $qb->andWhere('e.clockInAt >= :from')
                   ->setParameter('from', new \DateTimeImmutable($from . ' 00:00:00'), Types::DATETIME_IMMUTABLE);
            } catch (\Exception) {}
        }
        if ($to !== '') {
            try {
                $qb->andWhere('e.clockInAt <= :to')
                   ->setParameter('to', new \DateTimeImmutable($to . ' 23:59:59'), Types::DATETIME_IMMUTABLE);
            } catch (\Exception) {}
        }

        $entries = $qb->getQuery()->getResult();
        $names   = $this->staffNameMap($tenant);
        $breakThreshold = $this->findOrCreateSettings($tenant)->getBreakGapThresholdMinutes();

        $summary = []; // employee_id => ['minutes' => int, 'count' => int]
        foreach ($entries as $e) {
            $sum = $summary[$e->getEmployeeId()] ??= ['minutes' => 0, 'count' => 0];
            $summary[$e->getEmployeeId()] = [
                'minutes' => $sum['minutes'] + $this->durationMinutes($e),
                'count'   => $sum['count'] + 1,
            ];
        }

        return $this->json([
            'entries' => array_map(
                fn(TimeClockEntry $e) => $this->serializeTimeClockEntry(
                    $e,
                    $names[$e->getEmployeeId()] ?? '—',
                    $this->complianceChecker->check(
                        $this->durationMinutes($e),
                        $e->getClockInAt(),
                        $this->previousClockOutAt($tenant, $e->getEmployeeId(), $e->getClockInAt()),
                        $breakThreshold,
                        $e->pauseMinutes(),
                    ),
                ),
                $entries,
            ),
            // Gelöschte Fehlstempelungen im Zeitraum — nur als Nachweis (durchgestrichen
            // in den Schicht-Details), nie in Summen. Gleiche Sichtbarkeit wie die Einträge.
            'deleted_entries' => array_map(
                fn(TimeClockEntry $e) => $this->serializeTimeClockEntry($e, $names[$e->getEmployeeId()] ?? '—'),
                array_values(array_filter(
                    $this->timeClockEntries->findDeletedByTenantAndClockInRange(
                        $tenant->getId(),
                        new \DateTimeImmutable(($from !== '' ? $from : '1970-01-01') . ' 00:00:00'),
                        new \DateTimeImmutable(($to !== '' ? $to : '2999-12-31') . ' 23:59:59'),
                    ),
                    fn(TimeClockEntry $e) => $this->canSeeAllTimeClock($tenant, $viewer) || $e->getEmployeeId() === $viewer->getId()->toRfc4122(),
                )),
            ),
            'summary' => array_map(
                fn(string $employeeId, array $s) => [
                    'employee_id'   => $employeeId,
                    'employee_name' => $names[$employeeId] ?? '—',
                    'minutes'       => $s['minutes'],
                    'entry_count'   => $s['count'],
                ],
                array_keys($summary),
                array_values($summary),
            ),
        ]);
    }

    /**
     * GET /api/v1/admin/shift-plan/time-clock/plan-vs-actual?from=…&to=…&employeeNumber=…
     * Soll (Schichtplan) vs. Ist (Stempeluhr) pro Mitarbeiter und Tag. Gleiche
     * Sichtbarkeitsregel wie der Report: ohne gültige Mitarbeiter-Nummer nichts,
     * ohne Recht "alle Mitarbeiter" nur die eigenen Zeilen.
     */
    #[Route('/time-clock/plan-vs-actual', name: 'admin_time_clock_plan_vs_actual', methods: ['GET'])]
    public function planVsActual(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $viewer = $this->findViewerByNumber($tenant, (int) $request->query->get('employeeNumber', 0));
        if ($viewer === null) {
            return $this->json(['error' => 'Mitarbeiter-Nummer unbekannt.'], Response::HTTP_FORBIDDEN);
        }
        $all = $this->canSeeAllTimeClock($tenant, $viewer);

        try {
            $rows = ($this->comparePlanWithTimeClock)(new ComparePlanWithTimeClockQuery(
                $tenant->getId()->toRfc4122(),
                $request->query->getString('from'),
                $request->query->getString('to'),
                $all ? null : $viewer->getId()->toRfc4122(),
            ));
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['scope' => $all ? 'all' : 'own', 'rows' => $rows]);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // VERGESSENES AUSSTEMPELN: Prüfen · Korrigieren · Selbstauskunft
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * GET /api/v1/admin/shift-plan/time-clock/review?employeeNumber=…
     * Zu prüfende Einträge (automatisch beendet) — nur für Personen mit der
     * Berechtigung "zeiterfassung.korrigieren"; sonst leer mit can_review=false.
     */
    #[Route('/time-clock/review', name: 'admin_time_clock_review_list', methods: ['GET'])]
    public function timeClockReviewList(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $viewer = $this->findViewerByNumber($tenant, (int) $request->query->get('employeeNumber', 0));
        if ($viewer === null || !$this->canCorrectTimeClock($tenant, $viewer)) {
            return $this->json(['can_review' => false, 'entries' => []]);
        }

        $names = $this->staffNameMap($tenant);

        return $this->json([
            'can_review' => true,
            'entries'    => array_map(
                fn (TimeClockEntry $e) => $this->serializeTimeClockEntry($e, $names[$e->getEmployeeId()] ?? '—'),
                $this->timeClockEntries->findNeedingReview($tenant->getId()),
            ),
        ]);
    }

    /**
     * POST /api/v1/admin/shift-plan/time-clock/entries/{id}/review
     * { employeeNumber, action: confirm|correct, clock_in?, clock_out?, reason? }
     */
    #[Route('/time-clock/entries/{id}/review', name: 'admin_time_clock_review', methods: ['POST'])]
    public function timeClockReview(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $data   = json_decode($request->getContent(), true) ?? [];
        $viewer = $this->findViewerByNumber($tenant, (int) ($data['employeeNumber'] ?? 0));
        if ($viewer === null || !$this->canCorrectTimeClock($tenant, $viewer)) {
            return $this->json(['error' => 'Keine Berechtigung, Zeiten zu prüfen oder zu korrigieren.'], Response::HTTP_FORBIDDEN);
        }

        try {
            $entry = ($this->reviewTimeClockEntry)(new ReviewTimeClockEntryCommand(
                $tenant->getId()->toRfc4122(),
                $id,
                (string) ($data['action'] ?? ''),
                $viewer->getName(),
                $this->parseLocalDateTime($data['clock_in'] ?? null),
                $this->parseLocalDateTime($data['clock_out'] ?? null),
                isset($data['reason']) ? (string) $data['reason'] : null,
            ));
        } catch (TimeClockEntryNotFound $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->logger->info('Stempel-Eintrag geprüft', [
            'tenant' => $tenant->getId()->toRfc4122(), 'entry' => $id,
            'action' => $data['action'] ?? null, 'by' => $viewer->getEmployeeNumber(),
        ]);

        return $this->json($this->serializeTimeClockEntry($entry, $this->staffNameMap($tenant)[$entry->getEmployeeId()] ?? '—'));
    }

    /**
     * POST /api/v1/admin/shift-plan/time-clock/entries/{id}/report-clock-out
     * { employee_id, clock_out } — Angabe des Mitarbeiters beim nächsten Einstempeln.
     * Gleiche Vertrauensstufe wie das Ein-/Auschecken selbst (Kiosk, Mitarbeiter-ID).
     */
    #[Route('/time-clock/entries/{id}/report-clock-out', name: 'admin_time_clock_report_clock_out', methods: ['POST'])]
    public function timeClockReportClockOut(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $data  = json_decode($request->getContent(), true) ?? [];
        $staff = $this->resolveStaff(trim((string) ($data['employee_id'] ?? '')), $tenant);
        if ($staff === null) {
            return $this->json(['error' => 'Mitarbeiter nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }
        $clockOut = $this->parseLocalDateTime($data['clock_out'] ?? null);
        if ($clockOut === null) {
            return $this->json(['error' => 'Bitte eine gültige Uhrzeit angeben.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $entry = ($this->reportForgottenClockOut)(new ReportForgottenClockOutCommand(
                $tenant->getId()->toRfc4122(), $id, $staff->getId()->toRfc4122(), $staff->getName(), $clockOut,
            ));
        } catch (TimeClockEntryNotFound $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($this->serializeTimeClockEntry($entry, $staff->getName()));
    }

    private function parseLocalDateTime(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') return null;
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value);
        if ($d !== false && $d->format('Y-m-d\TH:i') === $value) return $d;
        $d = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $value);
        return $d === false ? null : $d->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    /**
     * Zeiten prüfen/korrigieren: Admin immer, sonst Berechtigung
     * 'zeiterfassung.korrigieren' aus der Rechte-Matrix (Tenant-uiSettings) —
     * Default wie im Frontend (PermissionsService): Manager ja, Staff nein.
     */
    private function canCorrectTimeClock(Tenant $tenant, Staff $viewer): bool
    {
        return StaffPermission::allows($tenant->getUiSettings()['permissions'] ?? [], $viewer->getRole(), StaffPermission::ZEITERFASSUNG_KORRIGIEREN);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // DATEV-EXPORT (Zeiterfassung → DATEV LODAS)
    // ═══════════════════════════════════════════════════════════════════════
    // Lesen/Exportieren: wer alle Zeiterfassungs-Werte sehen darf (dieselben
    // Daten wie im Report). Stammdaten ÄNDERN: nur Admin — eine falsch
    // zugeordnete Personalnummer bucht Stunden auf den falschen Mitarbeiter.

    /** GET /api/v1/admin/shift-plan/time-clock/datev/settings?employeeNumber=… */
    #[Route('/time-clock/datev/settings', name: 'admin_time_clock_datev_settings_get', methods: ['GET'])]
    public function datevSettings(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $viewer = $this->findViewerByNumber($tenant, (int) $request->query->get('employeeNumber', 0));
        if ($viewer === null || !$this->canSeeAllTimeClock($tenant, $viewer)) {
            return $this->json(['error' => 'Keine Berechtigung für den DATEV-Export.'], Response::HTTP_FORBIDDEN);
        }

        $settings = $this->em->getRepository(ShiftSettings::class)->findOneBy(['tenant' => $tenant])?->getDatevExportSettings()
            ?? DatevExportSettings::fromArray(null);

        return $this->json($this->serializeDatevSettings($tenant, $settings, $viewer));
    }

    /** PUT /api/v1/admin/shift-plan/time-clock/datev/settings?employeeNumber=… */
    #[Route('/time-clock/datev/settings', name: 'admin_time_clock_datev_settings_put', methods: ['PUT'])]
    public function saveDatevSettings(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $viewer = $this->findViewerByNumber($tenant, (int) $request->query->get('employeeNumber', 0));
        if ($viewer === null || $viewer->getRole() !== 'admin') {
            return $this->json(['error' => 'Nur Admins dürfen die DATEV-Stammdaten ändern.'], Response::HTTP_FORBIDDEN);
        }

        $data      = json_decode($request->getContent(), true);
        $data      = is_array($data) ? $data : [];
        $numbers   = is_array($data['personnel_numbers'] ?? null) ? $data['personnel_numbers'] : [];
        $lohnarten = is_array($data['lohnarten'] ?? null) ? $data['lohnarten'] : [];
        $excluded  = is_array($data['excluded'] ?? null) ? $data['excluded'] : [];

        // Nur Mitarbeiter DIESES Tenants zulassen — fremde oder erfundene IDs
        // dürfen nicht in die Konfiguration gelangen.
        $staffIds = array_fill_keys(array_keys($this->staffNameMap($tenant)), true);
        foreach ([$numbers, $lohnarten] as $map) {
            foreach ($map as $employeeId => $value) {
                if (!isset($staffIds[(string) $employeeId])) {
                    return $this->json(['error' => 'Unbekannter Mitarbeiter in den DATEV-Stammdaten.'], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                if (!is_scalar($value) && $value !== null) {
                    return $this->json(['error' => 'Ungültige Personalnummer oder Lohnart.'], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }
        }
        foreach ($excluded as $employeeId) {
            if (!is_string($employeeId) || !isset($staffIds[$employeeId])) {
                return $this->json(['error' => 'Unbekannter Mitarbeiter in den DATEV-Stammdaten.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        try {
            $settings = DatevExportSettings::create(
                is_scalar($data['berater_nr'] ?? null) ? (string) $data['berater_nr'] : null,
                is_scalar($data['mandanten_nr'] ?? null) ? (string) $data['mandanten_nr'] : null,
                is_scalar($data['lohnart_stunden'] ?? null) ? (string) $data['lohnart_stunden'] : null,
                $numbers,
                $lohnarten,
                array_values(array_unique($excluded)),
            );
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->findOrCreateSettings($tenant)->setDatevExportSettings($settings);
        $this->em->flush();

        $this->logger->info('DATEV-Stammdaten der Zeiterfassung geändert', [
            'tenant_id'  => $tenant->getId()->toRfc4122(),
            'changed_by' => $viewer->getId()->toRfc4122(),
        ]);

        return $this->json($this->serializeDatevSettings($tenant, $settings, $viewer));
    }

    /** GET /api/v1/admin/shift-plan/time-clock/datev/preview?month=YYYY-MM&employeeNumber=… */
    #[Route('/time-clock/datev/preview', name: 'admin_time_clock_datev_preview', methods: ['GET'])]
    public function datevPreview(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $viewer = $this->findViewerByNumber($tenant, (int) $request->query->get('employeeNumber', 0));
        if ($viewer === null || !$this->canSeeAllTimeClock($tenant, $viewer)) {
            return $this->json(['error' => 'Keine Berechtigung für den DATEV-Export.'], Response::HTTP_FORBIDDEN);
        }

        try {
            $export = ($this->prepareDatevExport)(new PrepareDatevExportQuery(
                $tenant->getId()->toRfc4122(),
                $request->query->getString('month'),
            ))['export'];
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json([
            'month'             => $export->period->toString(),
            'exportable'        => $export->isExportable(),
            'blockers'          => $export->blockers,
            'warnings'          => $export->warnings,
            'total_net_minutes' => $export->totalNetMinutes(),
            'lines'             => array_map(static fn (PayrollLine $l): array => [
                'employee_id'      => $l->employeeId,
                'employee_name'    => $l->employeeName,
                'personnel_number' => $l->personnelNumber,
                'entry_count'      => $l->entryCount,
                'gross_minutes'    => $l->grossMinutes,
                'pause_minutes'    => $l->pauseMinutes,
                'net_minutes'      => $l->netMinutes,
                'net_hours'        => $l->netHours(),
                'lohnart'          => $l->lohnart,
                'excluded'         => $l->excluded,
            ], $export->lines),
        ]);
    }

    /** GET /api/v1/admin/shift-plan/time-clock/datev/export?month=YYYY-MM&employeeNumber=… — LODAS-Datei */
    #[Route('/time-clock/datev/export', name: 'admin_time_clock_datev_export', methods: ['GET'])]
    public function datevExport(Request $request, #[CurrentUser] User $user): Response
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $viewer = $this->findViewerByNumber($tenant, (int) $request->query->get('employeeNumber', 0));
        if ($viewer === null || !$this->canSeeAllTimeClock($tenant, $viewer)) {
            return $this->json(['error' => 'Keine Berechtigung für den DATEV-Export.'], Response::HTTP_FORBIDDEN);
        }

        try {
            ['export' => $export, 'settings' => $settings] = ($this->prepareDatevExport)(new PrepareDatevExportQuery(
                $tenant->getId()->toRfc4122(),
                $request->query->getString('month'),
            ));

            if (!$export->isExportable()) {
                $this->logger->warning('DATEV-Export blockiert', [
                    'tenant_id' => $tenant->getId()->toRfc4122(),
                    'month'     => $export->period->toString(),
                    'blockers'  => $export->blockers,
                ]);
                return $this->json(['error' => implode(' ', $export->blockers), 'blockers' => $export->blockers], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $content  = $this->datevWriter->write($export, $settings);
            $fileName = $this->datevWriter->fileName($export, $settings);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Audit-Trail: wer hat wann welchen Monat an die Lohnabrechnung gegeben.
        $this->logger->info('DATEV-Export der Zeiterfassung erstellt', [
            'tenant_id'         => $tenant->getId()->toRfc4122(),
            'month'             => $export->period->toString(),
            'exported_by'       => $viewer->getId()->toRfc4122(),
            'lines'             => count($export->exportedLines()),
            'total_net_minutes' => $export->totalNetMinutes(),
        ]);

        return new Response($content, Response::HTTP_OK, [
            'Content-Type'        => 'text/plain; charset=windows-1252',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $fileName),
            'Cache-Control'       => 'no-store',
        ]);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // SWAP REQUESTS
    // ═══════════════════════════════════════════════════════════════════════

    /** GET /api/v1/admin/shift-plan/swaps */
    #[Route('/swaps', name: 'admin_shift_swaps_list', methods: ['GET'])]
    public function listSwaps(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $list = $this->em->getRepository(ShiftSwapRequest::class)->findBy(
            ['tenant' => $tenant],
            ['createdAt' => 'DESC'],
        );
        return $this->json(array_map($this->serializeSwap(...), $list));
    }

    /** POST /api/v1/admin/shift-plan/swaps */
    #[Route('/swaps', name: 'admin_shift_swaps_create', methods: ['POST'])]
    public function createSwap(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $data = json_decode($request->getContent(), true) ?? [];

        try { $date = new \DateTimeImmutable((string) ($data['date'] ?? '')); }
        catch (\Exception) {
            return $this->json(['error' => 'Ungültiges Datum.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $from = trim((string) ($data['from_employee_id'] ?? ''));
        $to   = trim((string) ($data['to_employee_id']   ?? ''));

        if ($from === '' || $to === '') {
            return $this->json(['error' => 'from_employee_id und to_employee_id erforderlich.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $from = $this->knownEmployeeId($from, $tenant);
        $to   = $this->knownEmployeeId($to, $tenant);
        if ($from === null || $to === null) {
            return $this->unknownEmployee();
        }

        $note = ($data['note'] ?? '') !== '' ? (string) $data['note'] : null;
        $swap = new ShiftSwapRequest($tenant, $from, $to, $date, $note);
        $this->em->persist($swap);
        $this->em->flush();

        return $this->json($this->serializeSwap($swap), Response::HTTP_CREATED);
    }

    /** PATCH /api/v1/admin/shift-plan/swaps/{id} */
    #[Route('/swaps/{id}', name: 'admin_shift_swaps_update', methods: ['PATCH'])]
    #[RequiresStaffPermission(StaffPermission::SCHICHTPLAN_BEARBEITEN)]
    public function updateSwap(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $swap = $this->resolveSwap($id, $tenant);
        if ($swap === null) {
            return $this->json(['error' => 'Anfrage nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $data   = json_decode($request->getContent(), true) ?? [];
        $status = trim((string) ($data['status'] ?? ''));
        $statusBefore = $swap->getStatus();
        if (in_array($status, ['pending', 'accepted', 'rejected'], true)) {
            $swap->setStatus($status);
        }

        $this->em->flush();

        if ($statusBefore !== $swap->getStatus() && in_array($swap->getStatus(), ['accepted', 'rejected'], true)) {
            $fmt = $this->shiftFormatter($tenant);
            $this->auditShift($tenant, $user, $request, StaffIdCheckPolicy::SHIFT_SWAP,
                $swap->getStatus() === 'accepted' ? 'swap_accepted' : 'swap_rejected',
                ['swap' => ['from' => null, 'to' => sprintf('%s → %s · %s',
                    $fmt->employee($swap->getFromEmployeeId()),
                    $fmt->employee($swap->getToEmployeeId()),
                    $swap->getDate()->format('d.m.Y'),
                )]],
                $swap->getDate(),
            );
        }

        return $this->json($this->serializeSwap($swap));
    }

    /** DELETE /api/v1/admin/shift-plan/swaps/{id} */
    #[Route('/swaps/{id}', name: 'admin_shift_swaps_delete', methods: ['DELETE'])]
    public function deleteSwap(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $swap = $this->resolveSwap($id, $tenant);
        if ($swap === null) {
            return $this->json(['error' => 'Anfrage nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $this->em->remove($swap);
        $this->em->flush();
        return $this->json(['ok' => true]);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // PDF PER MAIL
    // ═══════════════════════════════════════════════════════════════════════

    /** POST /api/v1/admin/shift-plan/send-pdf — im Browser erzeugtes PDF an Mitarbeiter mailen */
    #[Route('/send-pdf', name: 'admin_shift_plan_send_pdf', methods: ['POST'])]
    #[RequiresStaffPermission(StaffPermission::SCHICHTPLAN_VEROEFFENTLICHEN)]
    public function sendPdf(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->requireTenant($user);
        if ($tenant === null) return $this->noTenant();

        $data        = json_decode($request->getContent(), true) ?? [];
        $employeeIds = is_array($data['employee_ids'] ?? null) ? $data['employee_ids'] : [];
        $pdfBase64   = trim((string) ($data['pdf_base64'] ?? ''));
        $weekLabel   = trim((string) ($data['week_label'] ?? ''));
        $fileName    = trim((string) ($data['file_name']  ?? '')) ?: 'Schichtplan.pdf';

        if ($employeeIds === [] || $pdfBase64 === '') {
            return $this->json(['error' => 'employee_ids und pdf_base64 sind erforderlich.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $sent    = [];
        $skipped = [];

        foreach ($employeeIds as $id) {
            try {
                $uuid = Uuid::fromString((string) $id);
            } catch (\Throwable) {
                continue;
            }

            $staff = $this->em->getRepository(Staff::class)->find($uuid);
            if ($staff === null || $staff->getTenant()->getId()->toRfc4122() !== $tenant->getId()->toRfc4122()) {
                continue;
            }

            $email = $staff->getEmail();
            if ($email === null || $email === '') {
                $skipped[] = $staff->getName();
                continue;
            }

            $this->bus->dispatch(new SendShiftPlanPdf(
                tenantId:       $tenant->getId()->toRfc4122(),
                recipientEmail: $email,
                recipientName:  $staff->getName(),
                venueName:      $tenant->getName(),
                weekLabel:      $weekLabel,
                pdfBase64:      $pdfBase64,
                fileName:       $fileName,
            ));
            $sent[] = $staff->getName();
        }

        return $this->json(['sent' => $sent, 'skipped' => $skipped]);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Helpers
    // ═══════════════════════════════════════════════════════════════════════

    private function requireTenant(User $user): ?Tenant
    {
        return $user->getTenant();
    }

    private function noTenant(): JsonResponse
    {
        return $this->json(['error' => 'Kein Tenant.'], Response::HTTP_FORBIDDEN);
    }

    private function findOrCreateSettings(Tenant $tenant): ShiftSettings
    {
        $s = $this->em->getRepository(ShiftSettings::class)->findOneBy(['tenant' => $tenant]);
        if ($s === null) {
            $s = new ShiftSettings($tenant);
            $this->em->persist($s);
        }
        return $s;
    }

    private function resolveShift(string $id, Tenant $tenant): ?ShiftEntry
    {
        try { $uuid = Uuid::fromString($id); } catch (\Throwable) { return null; }
        $s = $this->em->getRepository(ShiftEntry::class)->find($uuid);
        if ($s === null || $s->getTenant()->getId()->toRfc4122() !== $tenant->getId()->toRfc4122()) return null;
        return $s;
    }

    private function resolveSwap(string $id, Tenant $tenant): ?ShiftSwapRequest
    {
        try { $uuid = Uuid::fromString($id); } catch (\Throwable) { return null; }
        $s = $this->em->getRepository(ShiftSwapRequest::class)->find($uuid);
        if ($s === null || $s->getTenant()->getId()->toRfc4122() !== $tenant->getId()->toRfc4122()) return null;
        return $s;
    }

    private function resolveStaff(string $employeeId, Tenant $tenant): ?Staff
    {
        try { $uuid = Uuid::fromString($employeeId); } catch (\Throwable) { return null; }
        $s = $this->em->getRepository(Staff::class)->find($uuid);
        if ($s === null || $s->getTenant()->getId()->toRfc4122() !== $tenant->getId()->toRfc4122()) return null;
        return $s;
    }

    /**
     * employee_id aus dem Request gegen die Mitarbeiter DIESES Tenants prüfen.
     *
     * Vorher wurde jeder beliebige Text gespeichert — u. a. landeten so die
     * Demo-Mitarbeiter des Frontends ("demo-1" …) als echte Verfügbarkeiten in
     * der DB, und eine ID eines fremden Tenants wäre ebenfalls angenommen worden.
     * Liefert die normalisierte ID (RFC4122, klein) zurück, damit Lookups per
     * employeeId nicht an Groß-/Kleinschreibung scheitern; null = unbekannt.
     *
     * @param array<string, true>|null $staffIds vorab geladene IDs (Bulk), sonst Einzel-Lookup
     */
    private function knownEmployeeId(string $employeeId, Tenant $tenant, ?array $staffIds = null): ?string
    {
        if ($staffIds !== null) {
            if (!Uuid::isValid($employeeId)) return null;
            $normalized = Uuid::fromString($employeeId)->toRfc4122();
            return isset($staffIds[$normalized]) ? $normalized : null;
        }

        return $this->resolveStaff($employeeId, $tenant)?->getId()->toRfc4122();
    }

    /** @return array<string, true> IDs aller Mitarbeiter des Tenants (für Bulk-Prüfung ohne N Queries) */
    private function staffIdSet(Tenant $tenant): array
    {
        $ids = [];
        foreach ($this->em->getRepository(Staff::class)->findBy(['tenant' => $tenant]) as $s) {
            $ids[$s->getId()->toRfc4122()] = true;
        }
        return $ids;
    }

    private function occupiedTarget(): JsonResponse
    {
        return $this->json(['error' => 'In dieser Zelle ist bereits eine Schicht eingetragen.'], Response::HTTP_CONFLICT);
    }

    private function unknownEmployee(): JsonResponse
    {
        return $this->json(['error' => 'Mitarbeiter nicht gefunden. Bitte die Seite neu laden.'], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /** @return array<string, string> employeeId (RFC4122) => Name */
    private function staffNameMap(Tenant $tenant): array
    {
        $map = [];
        foreach ($this->em->getRepository(Staff::class)->findBy(['tenant' => $tenant]) as $s) {
            $map[$s->getId()->toRfc4122()] = $s->getName();
        }
        return $map;
    }

    /** Löst die im Request mitgegebene Mitarbeiter-Nummer auf — null bei ungültiger/fehlender Nummer. */
    private function findViewerByNumber(Tenant $tenant, int $employeeNumber): ?Staff
    {
        if ($employeeNumber <= 0) return null;

        return $this->em->getRepository(Staff::class)->findOneBy([
            'tenant'         => $tenant,
            'employeeNumber' => $employeeNumber,
            'active'         => true,
        ]);
    }

    /**
     * Admin darf immer alle Zeiterfassungs-Werte sehen (hart, wie überall sonst
     * in der Berechtigungs-Matrix). Für andere Rollen entscheidet die im
     * Superadmin/Rechte-Bereich gepflegte Berechtigung
     * 'zeiterfassung.alle_mitarbeiter' — kommt aus tenant.uiSettings.permissions,
     * nie vom Client. Default wie in der Matrix angezeigt (StaffPermission):
     * vorher galt hier für Manager "nein", obwohl die Matrix "ja" zeigte.
     */
    private function canSeeAllTimeClock(Tenant $tenant, Staff $viewer): bool
    {
        return StaffPermission::allows($tenant->getUiSettings()['permissions'] ?? [], $viewer->getRole(), StaffPermission::ZEITERFASSUNG_ALLE);
    }

    private function durationMinutes(TimeClockEntry $e): int
    {
        $end = $e->getClockOutAt() ?? new \DateTimeImmutable();
        return (int) round(($end->getTimestamp() - $e->getClockInAt()->getTimestamp()) / 60);
    }

    private function serializeShift(ShiftEntry $s): array
    {
        return [
            'id'          => $s->getId()->toRfc4122(),
            'employee_id' => $s->getEmployeeId(),
            'date'        => $s->getDate()->format('Y-m-d'),
            'type'        => $s->getType(),
            'start_time'  => $s->getStartTime(),
            'end_time'    => $s->getEndTime(),
            'note'        => $s->getNote() ?? '',
        ];
    }

    private function serializeAvail(ShiftAvailability $a): array
    {
        return [
            'id'          => $a->getId()->toRfc4122(),
            'employee_id' => $a->getEmployeeId(),
            'weekday'     => $a->getWeekday(),
            'type'        => $a->getType(),
        ];
    }

    private function serializeTemplate(ShiftTemplate $t): array
    {
        return [
            'id'      => $t->getId()->toRfc4122(),
            'name'    => $t->getName(),
            'entries' => $t->getEntries(),
        ];
    }

    private function serializeSettings(ShiftSettings $s): array
    {
        return [
            'overtime_limit'            => $s->getOvertimeLimit(),
            'min_staff'                 => $s->getMinStaff(),
            'shift_times'               => $s->getShiftTimes(),
            'user_shifts'               => $s->getUserShifts(),
            'guests_per_staff_per_hour' => $s->getGuestsPerStaffPerHour(),
            'break_gap_threshold_minutes' => $s->getBreakGapThresholdMinutes(),
            'auto_close_after_minutes'    => $s->getAutoCloseAfterMinutes(),
        ];
    }

    /**
     * Stammdaten + Mitarbeiterliste (inkl. inaktiver) für die Personalnummern-
     * Zuordnung im DATEV-Dialog. `can_edit` spiegelt die serverseitige Regel aus
     * saveDatevSettings() — der Client blendet damit nur die Bedienelemente aus.
     */
    private function serializeDatevSettings(Tenant $tenant, DatevExportSettings $settings, Staff $viewer): array
    {
        $employees = [];
        foreach ($this->em->getRepository(Staff::class)->findBy(['tenant' => $tenant], ['employeeNumber' => 'ASC']) as $s) {
            $id          = $s->getId()->toRfc4122();
            $employees[] = [
                'id'               => $id,
                'name'             => $s->getName(),
                'employee_number'  => $s->getEmployeeNumber(),
                'active'           => $s->isActive(),
                'personnel_number' => $settings->personnelNumberFor($id),
                'lohnart'          => $settings->customLohnartFor($id),
                'excluded'         => $settings->isExcluded($id),
            ];
        }

        return [
            'berater_nr'      => $settings->getBeraterNr(),
            'mandanten_nr'    => $settings->getMandantenNr(),
            'lohnart_stunden' => $settings->getLohnartStunden(),
            'employees'       => $employees,
            'can_edit'        => $viewer->getRole() === 'admin',
        ];
    }

    private function serializeWage(ShiftWage $w): array
    {
        return [
            'id'          => $w->getId()->toRfc4122(),
            'employee_id' => $w->getEmployeeId(),
            'hourly_rate' => $w->getHourlyRate(),
            'minijob'     => $w->isMinijob(),
        ];
    }

    /** @param list<string> $violations Codes aus WorkingTimeComplianceChecker::check(). */
    private function serializeTimeClockEntry(TimeClockEntry $e, string $employeeName, array $violations = []): array
    {
        return [
            'id'             => $e->getId()->toRfc4122(),
            'employee_id'    => $e->getEmployeeId(),
            'employee_name'  => $employeeName,
            'clock_in_at'    => $e->getClockInAt()->format(\DateTimeInterface::ATOM),
            'clock_out_at'   => $e->getClockOutAt()?->format(\DateTimeInterface::ATOM),
            'note'           => $e->getNote() ?? '',
            'duration_minutes' => $this->durationMinutes($e),
            'open'           => $e->isOpen(),
            'on_pause'       => $e->isOnPause(),
            'pause_minutes'  => $e->pauseMinutes(),
            'pause_started_at' => $e->currentPauseStartedAt()?->format(\DateTimeInterface::ATOM),
            // Einzelne Pausen (Start/Ende, ATOM; end = null → läuft noch) für Auswertung/PDF.
            'pauses'         => array_map(
                static fn (array $p): array => ['start' => $p['start'], 'end' => $p['end']],
                $e->getPauses(),
            ),
            'violations'     => $violations,
            // Vergessenes Ausstempeln / Prüfung (TimeClockEntry::autoClose ff.)
            'auto_closed_at'     => $e->getAutoClosedAt()?->format(\DateTimeInterface::ATOM),
            'auto_close_reason'  => $e->getAutoCloseReason(),
            'review_status'      => $e->getReviewStatus(),
            'self_reported_clock_out_at' => $e->getSelfReportedClockOutAt()?->format(\DateTimeInterface::ATOM),
            'corrections'        => $e->getCorrections(),
            'deleted_at'         => $e->getDeletedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    /**
     * Ermittelt den Check-out-Zeitpunkt des letzten ABGESCHLOSSENEN Einsatzes
     * desselben Mitarbeiters vor `$beforeClockIn` — Basis für die Ruhezeit-
     * Prüfung (§5 ArbZG) in WorkingTimeComplianceChecker.
     */
    private function previousClockOutAt(Tenant $tenant, string $employeeId, \DateTimeImmutable $beforeClockIn): ?\DateTimeImmutable
    {
        $prev = $this->em->createQueryBuilder()
            ->select('e')->from(TimeClockEntry::class, 'e')
            ->where('e.tenant = :tenant')
            ->andWhere('e.employeeId = :employeeId')
            ->andWhere('e.clockOutAt IS NOT NULL')
            ->andWhere('e.deletedAt IS NULL')
            ->andWhere('e.clockInAt < :beforeClockIn')
            ->setParameter('tenant', $tenant->getId(), UuidType::NAME)
            ->setParameter('employeeId', $employeeId)
            ->setParameter('beforeClockIn', $beforeClockIn, Types::DATETIME_IMMUTABLE)
            ->orderBy('e.clockInAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $prev?->getClockOutAt();
    }

    private function serializeSwap(ShiftSwapRequest $r): array
    {
        return [
            'id'               => $r->getId()->toRfc4122(),
            'from_employee_id' => $r->getFromEmployeeId(),
            'to_employee_id'   => $r->getToEmployeeId(),
            'date'             => $r->getDate()->format('Y-m-d'),
            'status'           => $r->getStatus(),
            'note'             => $r->getNote() ?? '',
            'created_at'       => $r->getCreatedAt()->getTimestamp() * 1000,
        ];
    }
}
