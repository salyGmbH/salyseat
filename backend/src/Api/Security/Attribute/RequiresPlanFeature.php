<?php

declare(strict_types=1);

namespace App\Api\Security\Attribute;

/**
 * Wie {@see RequiresAddon}, aber für Funktionen, die ein Mindest-Plan freischaltet
 * (z. B. 'statistiken', 'notizen', 'bewertungen' — siehe TenantEntitlements::FEATURE_MIN_PLAN).
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class RequiresPlanFeature
{
    public function __construct(public readonly string $feature) {}
}
