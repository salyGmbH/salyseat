<?php

declare(strict_types=1);

namespace App\Api\Security;

use App\Module\User\Domain\Entity\User;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Sperrt Nutzer eines deaktivierten Tenants auch für bereits ausgestellte
 * JWTs. Der Login-Handler prüft das nur beim Anmelden; ein Token gilt aber bis
 * zu 30 Tage — ohne diese Prüfung könnte ein vom Betreiber gesperrter Tenant
 * einfach weiterarbeiten. Plattform-Admins haben keinen Tenant und sind nicht
 * betroffen.
 */
final class TenantActiveUserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if (!$user instanceof User) {
            return;
        }

        $tenant = $user->getTenant();
        if ($tenant !== null && !$tenant->isActive()) {
            throw new CustomUserMessageAccountStatusException('Dieses Konto ist deaktiviert.');
        }
    }

    public function checkPostAuth(UserInterface $user): void {}
}
