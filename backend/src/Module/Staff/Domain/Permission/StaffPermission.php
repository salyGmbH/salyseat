<?php

declare(strict_types=1);

namespace App\Module\Staff\Domain\Permission;

/**
 * Rechte-Matrix (Einstellungen → Rechte): welche Rolle was darf.
 *
 * Gespeichert wird sie als `permissions` in den Tenant-uiSettings
 * ({ role: { key: bool } }). Fehlt ein Wert, gilt der Default unten — er muss
 * mit DEFAULT_MATRIX im Frontend (PermissionsService) übereinstimmen, sonst
 * zeigt die Matrix ein Häkchen, das hier nicht gilt.
 *
 * Admin darf immer alles (nicht abschaltbar, sonst könnte sich ein Betrieb
 * selbst aussperren). Unbekannte Rollen dürfen nichts.
 */
final class StaffPermission
{
    public const ZEITERFASSUNG_ALLE           = 'zeiterfassung.alle_mitarbeiter';
    public const ZEITERFASSUNG_KORRIGIEREN    = 'zeiterfassung.korrigieren';
    public const SCHICHTPLAN_BEARBEITEN       = 'schichtplan.bearbeiten';
    public const SCHICHTPLAN_VEROEFFENTLICHEN = 'schichtplan.veroeffentlichen';
    public const EINSTELLUNGEN_BETRIEB        = 'einstellungen.betrieb';
    public const EINSTELLUNGEN_GAESTE         = 'einstellungen.gaeste';
    public const EINSTELLUNGEN_KONTO          = 'einstellungen.konto';

    /** Defaults für Manager und Staff; Admin steht nicht drin (immer erlaubt). */
    private const DEFAULTS = [
        'manager' => [
            self::ZEITERFASSUNG_ALLE           => true,
            self::ZEITERFASSUNG_KORRIGIEREN    => true,
            self::SCHICHTPLAN_BEARBEITEN       => true,
            self::SCHICHTPLAN_VEROEFFENTLICHEN => true,
            self::EINSTELLUNGEN_BETRIEB        => true,
            self::EINSTELLUNGEN_GAESTE         => true,
            self::EINSTELLUNGEN_KONTO          => false,
        ],
        'staff' => [
            self::ZEITERFASSUNG_ALLE           => false,
            self::ZEITERFASSUNG_KORRIGIEREN    => false,
            self::SCHICHTPLAN_BEARBEITEN       => false,
            self::SCHICHTPLAN_VEROEFFENTLICHEN => false,
            self::EINSTELLUNGEN_BETRIEB        => false,
            self::EINSTELLUNGEN_GAESTE         => false,
            self::EINSTELLUNGEN_KONTO          => false,
        ],
    ];

    /** Lesbare Namen für Fehlermeldungen (deutsch, wie in der Matrix). */
    private const LABELS = [
        self::ZEITERFASSUNG_ALLE           => 'Zeiterfassung: alle Mitarbeiter sehen',
        self::ZEITERFASSUNG_KORRIGIEREN    => 'Zeiten prüfen & korrigieren',
        self::SCHICHTPLAN_BEARBEITEN       => 'Schichtplan bearbeiten',
        self::SCHICHTPLAN_VEROEFFENTLICHEN => 'Schichtplan veröffentlichen',
        self::EINSTELLUNGEN_BETRIEB        => 'Einstellungen: Betrieb',
        self::EINSTELLUNGEN_GAESTE         => 'Einstellungen: Gäste-Kommunikation',
        self::EINSTELLUNGEN_KONTO          => 'Einstellungen: Konto & Integrationen',
    ];

    /** @param mixed $matrix `permissions` aus den uiSettings (beliebige Form, wird defensiv gelesen) */
    public static function allows(mixed $matrix, string $role, string $permission): bool
    {
        if ($role === 'admin') {
            return true;
        }
        $stored = is_array($matrix) && is_array($matrix[$role] ?? null) ? $matrix[$role] : [];
        if (array_key_exists($permission, $stored)) {
            return (bool) $stored[$permission];
        }

        return self::DEFAULTS[$role][$permission] ?? false;
    }

    public static function label(string $permission): string
    {
        return self::LABELS[$permission] ?? $permission;
    }
}
