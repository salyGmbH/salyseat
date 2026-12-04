<?php

declare(strict_types=1);

namespace App\Api\Security\Attribute;

/**
 * Die Aktion braucht eine per Mitarbeiter-ID ausgewiesene Person mit diesem
 * Recht aus der Rechte-Matrix (StaffPermission-Key oder SettingsArea::ADMIN_ONLY).
 * Sonst 403 — siehe StaffPermissionSubscriber.
 *
 * Woher die Nummer kommt: s. StaffPermissionGuard::numberFromRequest().
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class RequiresStaffPermission
{
    public function __construct(public readonly string $permission) {}
}
