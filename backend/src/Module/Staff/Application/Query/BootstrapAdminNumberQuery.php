<?php

declare(strict_types=1);

namespace App\Module\Staff\Application\Query;

use App\Module\Staff\Infrastructure\Persistence\DoctrineStaffRepository;
use App\Module\Tenant\Domain\Entity\Tenant;

/**
 * Mitarbeiternummer des Start-Admins (wird beim Anlegen des Tenants automatisch
 * erzeugt) — aber nur, solange er der einzige Mitarbeiter ist. Sobald weitere
 * Mitarbeiter existieren, null: dann soll die Nummer nicht mehr als Hinweis
 * im Entsperren-Dialog / in der Onboarding-Checkliste auftauchen.
 */
final class BootstrapAdminNumberQuery
{
    public function __construct(
        private readonly DoctrineStaffRepository $staff,
    ) {}

    public function __invoke(Tenant $tenant): ?int
    {
        $all = $this->staff->findByTenant($tenant);
        if (count($all) !== 1) {
            return null;
        }

        $only = $all[0];

        return $only->getRole() === 'admin' && $only->isActive() ? $only->getEmployeeNumber() : null;
    }
}
