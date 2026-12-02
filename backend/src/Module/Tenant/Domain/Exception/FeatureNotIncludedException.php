<?php

declare(strict_types=1);

namespace App\Module\Tenant\Domain\Exception;

/**
 * Das Abo des Tenants enthält die angefragte Funktion nicht (Add-on nicht gebucht
 * bzw. Plan zu niedrig). Bewusst KEINE \DomainException: viele Handler und Controller
 * fangen \DomainException ab und machen daraus eine 404/422 — hier soll immer ein
 * eindeutiges 403 entstehen (siehe EntitlementSubscriber).
 */
final class FeatureNotIncludedException extends \RuntimeException
{
    public function __construct(
        public readonly string $kind,   // 'addon' | 'plan'
        public readonly string $key,
    ) {
        parent::__construct('Diese Funktion ist in deinem Abo nicht enthalten.');
    }
}
