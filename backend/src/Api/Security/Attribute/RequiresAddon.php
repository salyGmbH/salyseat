<?php

declare(strict_types=1);

namespace App\Api\Security\Attribute;

/**
 * Der Controller (Klasse oder Methode) ist nur für Tenants mit gebuchtem bzw. im Plan
 * enthaltenem Add-on erreichbar. Sonst 403 — siehe EntitlementSubscriber.
 *
 * Gilt für eingeloggte Admin-Routen. Öffentliche Widget-Routen kennen den Tenant erst im
 * Controller (Public Key) und prüfen dort per TenantEntitlements::assertAddon().
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class RequiresAddon
{
    public function __construct(public readonly string $key) {}
}