<?php

declare(strict_types=1);

namespace App\Module\Tenant\Application;

use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Tenant\Domain\Exception\FeatureNotIncludedException;
use App\Module\Tenant\Domain\Repository\AddOnRepositoryInterface;

/**
 * Was ist im Abo eines Tenants enthalten? Einzige serverseitige Quelle für Plan- und
 * Add-on-Berechtigungen.
 *
 * Vorher sperrte nur das Admin-Frontend (planGuard/addonGuard) bezahlte Funktionen;
 * wer die API direkt aufrief, konnte Schichtplan, Gutscheine, PMS, Statistiken usw.
 * ohne Buchung nutzen. Die Regeln hier spiegeln bewusst admin/src/app/services/
 * plan.service.ts — bei Änderungen dort BEIDE Stellen anpassen.
 */
final class TenantEntitlements
{
    /** Rangfolge der Pläne. */
    private const PLAN_RANK = ['tisch' => 1, 'menu' => 2, 'maitre' => 3];

    /** Mindest-Plan je Funktion (spiegelt FEATURE_MIN_PLAN im Frontend). */
    private const FEATURE_MIN_PLAN = [
        'notizen'             => 'menu',
        'speisekarte'         => 'menu',
        'email-design'        => 'maitre',
        'schichtplan'         => 'maitre',
        'widget-tischauswahl' => 'maitre',
        'telefonassistent'    => 'maitre',
        'statistiken'         => 'menu',
        'bewertungen'         => 'menu',
    ];

    /** @var array<string, ?string>|null Add-on-Key => includedFromPlan (pro Request gecacht) */
    private ?array $includedFrom = null;

    public function __construct(
        private readonly AddOnRepositoryInterface $addons,
    ) {}

    /**
     * Add-on ist gebucht (uiSettings['addons']) ODER ab dem Plan automatisch enthalten
     * (Add-on-Katalog: includedFromPlan) — wie PlanService.hasAddon() im Frontend.
     */
    public function hasAddon(Tenant $tenant, string $key): bool
    {
        $booked = $tenant->getUiSettings()['addons'] ?? [];
        if (is_array($booked) && in_array($key, $booked, true)) {
            return true;
        }

        $from = $this->includedFrom()[$key] ?? null;

        return $from !== null && $this->rank($tenant->getPlan()) >= $this->rankOf($from);
    }

    /** Plan-abhängige Funktion (z. B. 'statistiken', 'notizen'). Unbekannte Funktion = gesperrt. */
    public function hasFeature(Tenant $tenant, string $feature): bool
    {
        $min = self::FEATURE_MIN_PLAN[$feature] ?? null;

        return $min !== null && $this->rank($tenant->getPlan()) >= self::PLAN_RANK[$min];
    }

    /** @throws FeatureNotIncludedException */
    public function assertAddon(Tenant $tenant, string $key): void
    {
        if (!$this->hasAddon($tenant, $key)) {
            throw new FeatureNotIncludedException('addon', $key);
        }
    }

    /** @throws FeatureNotIncludedException */
    public function assertFeature(Tenant $tenant, string $feature): void
    {
        if (!$this->hasFeature($tenant, $feature)) {
            throw new FeatureNotIncludedException('plan', $feature);
        }
    }

    private function rank(?string $plan): int
    {
        return $this->rankOf($plan ?? 'tisch');
    }

    private function rankOf(string $plan): int
    {
        // Unbekannter Plan-Wert zählt als niedrigster — nie versehentlich mehr freischalten.
        return self::PLAN_RANK[$plan] ?? 1;
    }

    /** @return array<string, ?string> */
    private function includedFrom(): array
    {
        if ($this->includedFrom === null) {
            $this->includedFrom = [];
            foreach ($this->addons->findAll() as $addon) {
                $this->includedFrom[$addon->getKey()] = $addon->getIncludedFromPlan();
            }
        }

        return $this->includedFrom;
    }
}
