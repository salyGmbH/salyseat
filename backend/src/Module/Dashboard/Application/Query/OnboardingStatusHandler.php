<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application\Query;

use App\Module\Staff\Application\Query\BootstrapAdminNumberQuery;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\DBAL\Connection;

/**
 * Einrichtungs-Checkliste fürs Dashboard: welche Grundschritte hat ein neuer
 * Kunde schon erledigt? Alles wird aus den echten Daten abgeleitet (kein
 * manuelles Abhaken nötig) — nur "Widget eingebunden" kann der Kunde zusätzlich
 * selbst bestätigen, weil eine Einbindung ohne bisherige Online-Buchung nicht
 * erkennbar ist.
 *
 * Zustand der Checkliste (ausgeblendet / manuell bestätigt) liegt in
 * uiSettings['onboarding'] — serverseitig verwaltet (TenantSettingsController::
 * SERVER_MANAGED_KEYS), damit andere Einstellungsseiten ihn nicht mit einem
 * alten Stand überschreiben.
 *
 * Alle Abfragen sind auf den Tenant gefiltert (direkt oder über venues).
 */
final class OnboardingStatusHandler
{
    public const STEPS = ['opening_hours', 'rooms_tables', 'widget_design', 'widget_embedded', 'first_reservation'];

    public function __construct(
        private readonly Connection                $dbal,
        private readonly BootstrapAdminNumberQuery $bootstrapAdmin,
    ) {}

    /**
     * @return array{steps: list<array{key: string, done: bool}>, doneCount: int, total: int, complete: bool, dismissed: bool, seenIncomplete: bool, adminStaffNumber: ?int}
     */
    public function __invoke(Tenant $tenant): array
    {
        $tid   = $tenant->getId()->toRfc4122();
        $ui    = $tenant->getUiSettings() ?? [];
        $state = is_array($ui['onboarding'] ?? null) ? $ui['onboarding'] : [];

        $hasOpenDay = (bool) $this->dbal->fetchOne(
            "SELECT 1 FROM opening_hours WHERE tenant_id = UNHEX(REPLACE(?, '-', '')) AND open = 1 LIMIT 1",
            [$tid],
        );

        // Tische leben im JSON-Layout des Raums (venues.layout.tables)
        $hasTables = (bool) $this->dbal->fetchOne(
            "SELECT 1 FROM venues
              WHERE tenant_id = UNHEX(REPLACE(?, '-', '')) AND active = 1
                AND JSON_LENGTH(JSON_EXTRACT(layout, '$.tables')) > 0
              LIMIT 1",
            [$tid],
        );

        $hasDesign = !empty($ui['widgetDesign']);

        // Widget-Buchungen haben source = 'online' (Widget\ReservationController)
        $hasOnline = (bool) $this->dbal->fetchOne(
            "SELECT 1 FROM reservations r JOIN venues v ON v.id = r.venue_id
              WHERE v.tenant_id = UNHEX(REPLACE(?, '-', '')) AND r.source = 'online' LIMIT 1",
            [$tid],
        );

        $hasAny = $hasOnline || (bool) $this->dbal->fetchOne(
            "SELECT 1 FROM reservations r JOIN venues v ON v.id = r.venue_id
              WHERE v.tenant_id = UNHEX(REPLACE(?, '-', '')) LIMIT 1",
            [$tid],
        );

        $done = [
            'opening_hours'     => $hasOpenDay,
            'rooms_tables'      => $hasTables,
            'widget_design'     => $hasDesign,
            'widget_embedded'   => $hasOnline || !empty($state['widgetEmbedded']),
            'first_reservation' => $hasAny,
        ];

        $steps     = array_map(static fn (string $k) => ['key' => $k, 'done' => $done[$k]], self::STEPS);
        $doneCount = count(array_filter($done));

        return [
            'steps'     => $steps,
            'doneCount' => $doneCount,
            'total'     => count(self::STEPS),
            'complete'  => $doneCount === count(self::STEPS),
            'dismissed' => !empty($state['dismissed']),
            // Hat der Kunde die Checkliste schon einmal unvollständig gesehen? Nur dann
            // zeigt das Dashboard nach dem letzten Schritt den Glückwunsch — bestehende,
            // längst eingerichtete Kunden sollen nach dem Update keinen sehen.
            'seenIncomplete' => !empty($state['seenIncomplete']),
            // Nummer des Start-Admins zum Entsperren von Mitarbeiter & Rechte — nur
            // solange er der einzige Mitarbeiter ist, sonst null (kein eigener Schritt,
            // damit fertige Kunden ihre Checkliste nicht plötzlich wieder sehen).
            'adminStaffNumber' => ($this->bootstrapAdmin)($tenant),
        ];
    }
}
