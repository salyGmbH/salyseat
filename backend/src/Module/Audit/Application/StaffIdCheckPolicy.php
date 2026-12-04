<?php

declare(strict_types=1);

namespace App\Module\Audit\Application;

use App\Module\Tenant\Domain\Entity\Tenant;

/**
 * Liest die Mitarbeiter-ID-Abfrage-Konfiguration (tenant.uiSettings.staffIdCheck)
 * serverseitig — Gegenstück zu staffIdActionEnabled() im Admin-Frontend
 * (services/staff-id-check.service.ts). Beide müssen dieselben Regeln haben:
 *
 *  - Aktionen mit Rechteprüfung   → immer aktiv (ALWAYS, s. u.)
 *  - Hauptschalter aus            → keine Aktion aktiv
 *  - `actions` fehlt (Alt-Config) → die vier ursprünglichen Reservierungs-Aktionen
 *  - sonst                        → genau die angehakten Aktionen
 */
final class StaffIdCheckPolicy
{
    public const RESERVATION_CREATE  = 'reservation_create';
    public const RESERVATION_EDIT    = 'reservation_edit';
    public const RESERVATION_CANCEL  = 'reservation_cancel';
    public const RESERVATION_NO_SHOW = 'reservation_no_show';
    public const RESERVATION_PAYMENT = 'reservation_payment';
    public const VOUCHER_CREATE      = 'voucher_create';
    public const VOUCHER_REDEEM      = 'voucher_redeem';
    public const VOUCHER_DELETE      = 'voucher_delete';
    public const PACKAGES_SAVE       = 'packages_save';
    public const OPENING_HOURS_SAVE  = 'opening_hours_save';
    public const SHIFT_EDIT          = 'shift_edit';
    public const SHIFT_SWAP          = 'shift_swap';

    private const LEGACY_ACTIONS = [
        self::RESERVATION_CREATE,
        self::RESERVATION_EDIT,
        self::RESERVATION_CANCEL,
        self::RESERVATION_NO_SHOW,
    ];

    /**
     * Schichtplan und Einstellungen prüfen Rechte der Person (Rechte-Matrix) —
     * die Mitarbeiter-ID ist dort Pflicht und damit auch der Verlauf. Gegenstück
     * zu ALWAYS_IDENTIFIED im Frontend; in der Auswahl stehen sie nicht mehr.
     */
    private const ALWAYS = [
        self::SHIFT_EDIT,
        self::SHIFT_SWAP,
        self::PACKAGES_SAVE,
        self::OPENING_HOURS_SAVE,
    ];

    public function isEnabled(Tenant $tenant, string $check): bool
    {
        return self::isEnabledIn($tenant->getUiSettings()['staffIdCheck'] ?? null, $check);
    }

    /** Pure Variante für Tests und für Aufrufer, die die Settings schon in der Hand haben. */
    public static function isEnabledIn(mixed $config, string $check): bool
    {
        if (in_array($check, self::ALWAYS, true)) {
            return true;
        }
        if (!is_array($config) || empty($config['enabled'])) {
            return false;
        }
        if (!isset($config['actions']) || !is_array($config['actions'])) {
            return in_array($check, self::LEGACY_ACTIONS, true);
        }

        return !empty($config['actions'][$check]);
    }
}
