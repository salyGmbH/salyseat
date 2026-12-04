<?php

declare(strict_types=1);

namespace App\Module\Staff\Application\Permission;

use App\Module\Staff\Domain\Entity\Staff;
use App\Module\Staff\Domain\Permission\SettingsArea;
use App\Module\Staff\Domain\Permission\StaffPermission;
use App\Module\Staff\Infrastructure\Persistence\DoctrineStaffRepository;
use App\Module\Tenant\Domain\Entity\Tenant;
use Symfony\Component\HttpFoundation\Request;

/**
 * Prüft Rechte der Person, die sich per Mitarbeiter-ID ausgewiesen hat.
 *
 * Der Admin-Login ist im Restaurant meist ein geteiltes Konto — WER gerade
 * handelt, kennt das System nur über die Mitarbeiter-Nummer. Für geschützte
 * Aktionen ist sie deshalb Pflicht (unabhängig vom Schalter "Mitarbeiter-ID-
 * Abfrage", der nur die Protokollierung steuert). Ohne Nummer oder mit
 * unbekannter/inaktiver Nummer → abgelehnt.
 */
final class StaffPermissionGuard
{
    public function __construct(private readonly DoctrineStaffRepository $staff) {}

    /** @throws PermissionDenied */
    public function require(Tenant $tenant, int $employeeNumber, string $permission): Staff
    {
        $person = $this->identify($tenant, $employeeNumber);
        if (!$this->allows($tenant, $person, $permission)) {
            throw PermissionDenied::missing($permission === SettingsArea::ADMIN_ONLY
                ? 'nur für Admins'
                : StaffPermission::label($permission));
        }

        return $person;
    }

    /**
     * Bereiche, für die ein Tenant die Mitarbeiter-ID abschalten kann
     * (Einstellungen → Rechte → "Mitarbeiter-ID beim Öffnen der Einstellungen").
     * Bewusst NICHT dabei: ADMIN_ONLY (Rechte-Matrix, staffIdCheck selbst,
     * Mitarbeiter-Tags) — sonst könnte jeder mit dem geteilten Login den
     * Schalter zurückdrehen oder sich selbst Rechte geben — und der Schichtplan.
     */
    private const WAIVABLE_SETTINGS_AREAS = [
        StaffPermission::EINSTELLUNGEN_BETRIEB,
        StaffPermission::EINSTELLUNGEN_GAESTE,
        StaffPermission::EINSTELLUNGEN_KONTO,
    ];

    /**
     * Braucht der Tenant beim Ändern von Einstellungen eine ausgewiesene Person?
     * Default true: nur ein ausdrückliches `staffIdCheck.settings = false` schaltet
     * es ab — bestehende Tenants ohne den Wert behalten das bisherige Verhalten.
     */
    public static function settingsIdentificationRequired(Tenant $tenant): bool
    {
        $cfg = $tenant->getUiSettings()['staffIdCheck'] ?? null;

        return !is_array($cfg) || ($cfg['settings'] ?? true) !== false;
    }

    /**
     * Entfällt die Personen-Prüfung für dieses Recht? Dann darf das eingeloggte
     * (geteilte) Konto die Aktion ohne Mitarbeiter-ID ausführen — die Rechte-
     * Matrix gilt für diesen Bereich nicht. Bewusste Entscheidung des Tenants.
     */
    public function isWaived(Tenant $tenant, string $permission): bool
    {
        return in_array($permission, self::WAIVABLE_SETTINGS_AREAS, true)
            && !self::settingsIdentificationRequired($tenant);
    }

    /** Ohne Exception — z. B. für "darf die Person das sehen?". */
    public function allows(Tenant $tenant, Staff $person, string $permission): bool
    {
        if ($permission === SettingsArea::ADMIN_ONLY) {
            return $person->getRole() === 'admin';
        }

        return StaffPermission::allows($tenant->getUiSettings()['permissions'] ?? [], $person->getRole(), $permission);
    }

    /**
     * Mitarbeiter-Nummer der handelnden Person aus dem Request, in dieser Reihenfolge:
     *  1. Body `actingEmployeeNumber` — ausdrücklich für diese Aktion bestätigt
     *     (z. B. Rechte-Seite "als Admin entsperren"), schlägt deshalb die
     *     allgemein angemeldete Person,
     *  2. Query `acting_staff` — hängt das Admin-Frontend automatisch an, solange
     *     jemand im Bereich angemeldet ist (kein eigener Header: der bräuchte eine
     *     CORS-/nginx-Freigabe),
     *  3. Body/Query `performed_by_employee_number` (Mitarbeiter-ID-Abfrage).
     */
    public static function numberFromRequest(Request $request): int
    {
        $body = json_decode($request->getContent(), true);
        $body = is_array($body) ? $body : [];
        if ((int) ($body['actingEmployeeNumber'] ?? 0) > 0) {
            return (int) $body['actingEmployeeNumber'];
        }
        if ($request->query->has('acting_staff')) {
            return (int) $request->query->get('acting_staff');
        }
        if ((int) ($body['performed_by_employee_number'] ?? 0) > 0) {
            return (int) $body['performed_by_employee_number'];
        }

        return (int) $request->query->get('performed_by_employee_number', 0);
    }

    /** @throws PermissionDenied */
    public function identify(Tenant $tenant, int $employeeNumber): Staff
    {
        $person = $employeeNumber > 0 ? $this->staff->findActiveByTenantAndNumber($tenant, $employeeNumber) : null;
        if ($person === null) {
            throw PermissionDenied::notIdentified();
        }

        return $person;
    }
}
