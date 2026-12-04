<?php

declare(strict_types=1);

namespace App\Module\Staff\Domain\Permission;

/**
 * Welche Berechtigung braucht es, um einen Einstellungs-Schlüssel (Top-Level-
 * Key der Tenant-uiSettings) zu ÄNDERN?
 *
 * Jede Einstellungsseite schickt den kompletten Settings-Snapshot zurück — es
 * zählen deshalb nur Schlüssel, deren Wert sich tatsächlich ändert (das macht
 * der Controller). Zuordnung nach der Seite, auf der der Wert gepflegt wird.
 *
 * Unbekannte Schlüssel → Konto (strengste Stufe): ein neuer Settings-Wert, der
 * hier vergessen wurde, ist dann nur für Admins änderbar statt für jeden — das
 * fällt beim Testen auf, statt still eine Lücke zu lassen.
 */
final class SettingsArea
{
    /** Nur Admin — nicht über die Matrix freigebbar. */
    public const ADMIN_ONLY = 'admin';

    private const MAP = [
        // Betrieb: Öffnungszeiten, Reservierungsregeln, Status & Kennzeichnungen, Packages
        'statuses'                 => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'statusView'               => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'hinweise'                 => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'hinweisView'              => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'gasttypen'                => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'gastView'                 => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'allergene'                => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'allergenView'             => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'sortMode'                 => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'reservationTiming'        => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'getraenkeReminder'        => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'noShowAutoBlockThreshold' => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'vipThreshold'             => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'autoCheckoutEnabled'      => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'guestWinbackSettings'     => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'planPanEnabled'           => StaffPermission::EINSTELLUNGEN_BETRIEB,
        'packages'                 => StaffPermission::EINSTELLUNGEN_BETRIEB,

        // Gäste-Kommunikation: Online-Buchung, E-Mails, Speisekarte, Sprachen, Gutschein-Design, Bewertungen
        'widgetDesign'             => StaffPermission::EINSTELLUNGEN_GAESTE,
        'widgetFunctional'         => StaffPermission::EINSTELLUNGEN_GAESTE,
        'emailSettings'            => StaffPermission::EINSTELLUNGEN_GAESTE,
        'speisekarteKonfiguration' => StaffPermission::EINSTELLUNGEN_GAESTE,
        'widgetLanguage'           => StaffPermission::EINSTELLUNGEN_GAESTE,
        'adminLanguage'            => StaffPermission::EINSTELLUNGEN_GAESTE,
        'gutscheinDesign'          => StaffPermission::EINSTELLUNGEN_GAESTE,
        'guestReviewSettings'      => StaffPermission::EINSTELLUNGEN_GAESTE,

        // Konto & Integrationen: Zahlungen, Bankdaten, Login/Sitzung, Darstellung
        'stripeSettings'           => StaffPermission::EINSTELLUNGEN_KONTO,
        'bankDetails'              => StaffPermission::EINSTELLUNGEN_KONTO,
        'sessionTtlSeconds'        => StaffPermission::EINSTELLUNGEN_KONTO,
        'themeMode'                => StaffPermission::EINSTELLUNGEN_KONTO,

        // Mitarbeiter & Rechte: nur Admin
        'mitarbeiterTags'          => self::ADMIN_ONLY,
        'permissions'              => self::ADMIN_ONLY,
        'staffIdCheck'             => self::ADMIN_ONLY,
    ];

    /** @return string StaffPermission-Key oder ADMIN_ONLY */
    public static function requiredFor(string $settingsKey): string
    {
        return self::MAP[$settingsKey] ?? StaffPermission::EINSTELLUNGEN_KONTO;
    }

    /**
     * Rechte, die das Speichern von $incoming braucht — nur für Schlüssel, deren
     * Wert sich gegenüber $existing tatsächlich ändert. Objekt-Schlüssel werden
     * sortiert verglichen: baut eine Seite ein Objekt neu auf ({delay, enabled}
     * statt {enabled, delay}), ist das keine Änderung.
     *
     * @param array<string, mixed> $incoming
     * @param array<string, mixed> $existing
     * @return list<string> StaffPermission-Keys bzw. ADMIN_ONLY, ohne Duplikate
     */
    public static function requiredForChanges(array $incoming, array $existing): array
    {
        $required = [];
        foreach ($incoming as $key => $value) {
            if (!self::sameValue($value, $existing[$key] ?? null)) {
                $required[self::requiredFor((string) $key)] = true;
            }
        }

        return array_keys($required);
    }

    private static function sameValue(mixed $a, mixed $b): bool
    {
        $canon = static function (mixed $v) use (&$canon): mixed {
            if (!is_array($v)) {
                return $v;
            }
            if (!array_is_list($v)) {
                ksort($v);
            }

            return array_map($canon, $v);
        };

        return json_encode($canon($a)) === json_encode($canon($b));
    }
}
