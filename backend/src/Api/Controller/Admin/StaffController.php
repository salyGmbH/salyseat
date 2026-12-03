<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Module\Shift\Application\Service\DatevEmployeeDataEraser;
use App\Module\Staff\Application\Query\BootstrapAdminNumberQuery;
use App\Module\Staff\Domain\Entity\Staff;
use App\Module\Staff\Infrastructure\Persistence\DoctrineStaffRepository;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Tenant\Infrastructure\Persistence\DoctrineTenantRepository;
use App\Module\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

#[Route('/staff')]
class StaffController extends AbstractController
{
    private const VALID_ROLES = ['admin', 'manager', 'staff'];

    /** Tag-Key, der automatisch mit der Rolle 'admin' mitgeführt wird — s. syncAdminTag(). */
    private const ADMIN_TAG_KEY = 'admin';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DoctrineStaffRepository $repo,
        private readonly DoctrineTenantRepository $tenants,
        private readonly DatevEmployeeDataEraser $datevEraser,
    ) {}

    #[Route('', name: 'admin_staff_list', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant.'], Response::HTTP_FORBIDDEN);
        }

        return $this->json(array_map($this->serialize(...), $this->repo->findByTenant($tenant)));
    }

    /**
     * Hinweis für den Entsperren-Dialog: Nummer des Start-Admins, solange er der
     * einzige Mitarbeiter ist (sonst null) — s. BootstrapAdminNumberQuery.
     */
    #[Route('/unlock-hint', name: 'admin_staff_unlock_hint', methods: ['GET'])]
    public function unlockHint(#[CurrentUser] User $user, BootstrapAdminNumberQuery $bootstrapAdmin): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant.'], Response::HTTP_FORBIDDEN);
        }

        return $this->json(['employeeNumber' => $bootstrapAdmin($tenant)]);
    }

    #[Route('/verify', name: 'admin_staff_verify', methods: ['POST'])]
    public function verify(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant.'], Response::HTTP_FORBIDDEN);
        }

        $data   = json_decode($request->getContent(), true) ?? [];
        $number = (int) ($data['employeeNumber'] ?? 0);

        $staff = $number > 0 ? $this->repo->findActiveByTenantAndNumber($tenant, $number) : null;
        if ($staff === null) {
            return $this->json(['error' => 'Mitarbeiter-Nummer nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'id'   => $staff->getId()->toRfc4122(),
            'name' => $staff->getName(),
            'role' => $staff->getRole(),
        ]);
    }

    #[Route('', name: 'admin_staff_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant.'], Response::HTTP_FORBIDDEN);
        }

        $authError = $this->assertActingAdmin($request, $tenant);
        if ($authError !== null) {
            return $authError;
        }

        $data  = json_decode($request->getContent(), true) ?? [];
        $name  = trim((string) ($data['name'] ?? ''));
        $email = isset($data['email']) && $data['email'] !== '' ? (string) $data['email'] : null;
        $role  = (string) ($data['role'] ?? 'staff');

        if ($name === '') {
            return $this->json(['error' => 'Name ist erforderlich.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!in_array($role, self::VALID_ROLES, true)) {
            return $this->json(['error' => 'Ungültige Rolle.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $number = $this->repo->nextEmployeeNumber($tenant);
        $staff  = new Staff($tenant, $number, $name, $email, $role);

        if (isset($data['tags']) && is_array($data['tags'])) {
            $staff->setTags(array_values(array_filter($data['tags'], 'is_string')));
        }
        $this->syncAdminTag($staff, $tenant);

        $this->em->persist($staff);
        $this->em->flush();

        return $this->json($this->serialize($staff), Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'admin_staff_update', methods: ['PATCH'])]
    public function update(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant.'], Response::HTTP_FORBIDDEN);
        }

        $authError = $this->assertActingAdmin($request, $tenant);
        if ($authError !== null) {
            return $authError;
        }

        $staff = $this->resolveStaff($id, $user);
        if ($staff === null) {
            return $this->json(['error' => 'Mitarbeiter nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true) ?? [];

        if (isset($data['name']) && trim((string) $data['name']) !== '') {
            $staff->setName((string) $data['name']);
        }
        if (array_key_exists('email', $data)) {
            $staff->setEmail($data['email'] !== '' ? (string) $data['email'] : null);
        }
        if (isset($data['role']) && in_array($data['role'], self::VALID_ROLES, true)) {
            $staff->setRole((string) $data['role']);
        }
        if (isset($data['active'])) {
            $staff->setActive((bool) $data['active']);
        }
        if (array_key_exists('tags', $data) && is_array($data['tags'])) {
            $staff->setTags(array_values(array_filter($data['tags'], 'is_string')));
        }
        $this->syncAdminTag($staff, $tenant);

        $this->em->flush();

        return $this->json($this->serialize($staff));
    }

    #[Route('/{id}', name: 'admin_staff_delete', methods: ['DELETE'])]
    public function delete(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant.'], Response::HTTP_FORBIDDEN);
        }

        $authError = $this->assertActingAdmin($request, $tenant);
        if ($authError !== null) {
            return $authError;
        }

        $staff = $this->resolveStaff($id, $user);
        if ($staff === null) {
            return $this->json(['error' => 'Mitarbeiter nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        // DATEV-Personalnummer & Co. mitlöschen (Datenminimierung) — ohne eigenen
        // flush(), damit beides in derselben Transaktion landet.
        $this->datevEraser->forget($tenant, $staff->getId()->toRfc4122());

        $this->em->remove($staff);
        $this->em->flush();

        return $this->json(['ok' => true]);
    }

    /**
     * Prüft die im Request mitgeschickte Mitarbeiter-Nummer (`actingEmployeeNumber`)
     * gegen den Staff-Datensatz des Tenants — nur Rolle 'admin' darf Mitarbeiter
     * anlegen/ändern/löschen. Bewusst keine ROLE_SUPER_ADMIN-Alternative mehr:
     * diese Prüfung ist die einzige Autorisierung für diese Endpoints.
     */
    private function assertActingAdmin(Request $request, Tenant $tenant): ?JsonResponse
    {
        $data   = json_decode($request->getContent(), true) ?? [];
        $number = (int) ($data['actingEmployeeNumber'] ?? 0);

        if ($number <= 0) {
            return $this->json(['error' => 'Mitarbeiter-ID erforderlich.'], Response::HTTP_FORBIDDEN);
        }

        $staff = $this->repo->findActiveByTenantAndNumber($tenant, $number);
        if ($staff === null || $staff->getRole() !== 'admin') {
            return $this->json(['error' => 'Nur Mitarbeiter mit der Rolle Admin dürfen das.'], Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    /**
     * Hält den Tag 'admin' konsistent mit der aktuellen Rolle: wird automatisch
     * gesetzt, sobald ein Mitarbeiter die Rolle 'admin' hat, und automatisch
     * wieder entfernt, sobald er sie verliert — alle anderen (manuell vom
     * Tenant gesetzten) Tags bleiben davon unberührt. Legt die Tag-Definition
     * (Label + Farbe) einmalig in tenant.uiSettings.mitarbeiterTags an, falls
     * sie noch nicht existiert, damit der Tag sofort sichtbar/filterbar ist
     * (z.B. im Schichtplan-Filter), ohne dass der Tenant sie manuell anlegen muss.
     */
    private function syncAdminTag(Staff $staff, Tenant $tenant): void
    {
        $tags    = $staff->getTags();
        $hasTag  = in_array(self::ADMIN_TAG_KEY, $tags, true);
        $isAdmin = $staff->getRole() === 'admin';

        if ($isAdmin && !$hasTag) {
            $staff->setTags([...$tags, self::ADMIN_TAG_KEY]);
        } elseif (!$isAdmin && $hasTag) {
            $staff->setTags(array_values(array_filter($tags, fn (string $t) => $t !== self::ADMIN_TAG_KEY)));
        }

        if (!$isAdmin) {
            return;
        }

        $settings = $tenant->getUiSettings() ?? [];
        $existing = $settings['mitarbeiterTags'] ?? [];
        $alreadyDefined = count(array_filter(
            $existing,
            fn (array $t) => ($t['key'] ?? null) === self::ADMIN_TAG_KEY,
        )) > 0;

        if (!$alreadyDefined) {
            $existing[] = ['key' => self::ADMIN_TAG_KEY, 'label' => 'Admin', 'color' => '#dc2626'];
            $settings['mitarbeiterTags'] = $existing;
            $tenant->setUiSettings($settings);
            $this->tenants->save($tenant);
        }
    }

    private function resolveStaff(string $id, User $user): ?Staff
    {
        $tenant = $user->getTenant();
        if ($tenant === null) return null;

        try {
            $uuid = Uuid::fromString($id);
        } catch (\Throwable) {
            return null;
        }

        $staff = $this->repo->findById($uuid);
        if ($staff === null || $staff->getTenant()->getId()->toRfc4122() !== $tenant->getId()->toRfc4122()) {
            return null;
        }

        return $staff;
    }

    private function serialize(Staff $s): array
    {
        return [
            'id'              => $s->getId()->toRfc4122(),
            'employee_number' => $s->getEmployeeNumber(),
            'name'            => $s->getName(),
            'email'           => $s->getEmail(),
            'role'            => $s->getRole(),
            'active'          => $s->isActive(),
            'tags'            => $s->getTags(),
            'created_at'      => $s->getCreatedAt()->format('Y-m-d'),
        ];
    }
}
