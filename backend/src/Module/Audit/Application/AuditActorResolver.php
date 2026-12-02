<?php

declare(strict_types=1);

namespace App\Module\Audit\Application;

use App\Module\Staff\Infrastructure\Persistence\DoctrineStaffRepository;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\User\Domain\Entity\User;
use Symfony\Component\HttpFoundation\Request;

final class AuditActorResolver
{
    public function __construct(
        private readonly DoctrineStaffRepository $staffRepo,
    ) {}

    /**
     * Baut den Actor aus eingeloggtem User + optional mitgeschickter Mitarbeiter-Nummer
     * (`performed_by_employee_number`, "Mitarbeiter-ID-Abfrage").
     *
     * Reiner Protokollierungszweck, keine Autorisierung — ist die Nummer
     * ungültig/unbekannt/inaktiv, wird nur der User protokolliert statt die
     * Aktion abzulehnen. Der Name wird hier aus der DB aufgelöst und nicht vom
     * Client übernommen, sonst könnte das Frontend beliebige Namen eintragen.
     */
    public function resolve(User $user, Tenant $tenant, array $requestData): AuditActor
    {
        $employeeNumber = null;
        $staffName      = null;

        $number = (int) ($requestData['performed_by_employee_number'] ?? 0);
        if ($number > 0) {
            $staff = $this->staffRepo->findActiveByTenantAndNumber($tenant, $number);
            if ($staff !== null) {
                $employeeNumber = $number;
                $staffName      = $staff->getName();
            }
        }

        return new AuditActor(
            userId:         $user->getId(),
            userLabel:      $user->getDisplayName() ?: $user->getEmail(),
            employeeNumber: $employeeNumber,
            staffName:      $staffName,
        );
    }

    /**
     * Wie resolve(), liest die Nummer aber aus Body ODER Query-String — für
     * Endpoints, deren Body kein Objekt ist (z. B. PUT /opening-hours = Liste der
     * Wochentage) oder bei DELETE ohne Body.
     */
    public function resolveFromRequest(User $user, Tenant $tenant, Request $request): AuditActor
    {
        $body   = json_decode($request->getContent(), true);
        $number = is_array($body) && isset($body['performed_by_employee_number'])
            ? $body['performed_by_employee_number']
            : $request->query->get('performed_by_employee_number');

        return $this->resolve($user, $tenant, ['performed_by_employee_number' => $number]);
    }
}
