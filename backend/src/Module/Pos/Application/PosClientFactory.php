<?php

declare(strict_types=1);

namespace App\Module\Pos\Application;

use App\Module\Pos\Domain\Gateway\PosReadClientInterface;
use App\Module\Pos\Domain\PosCredentials;
use App\Module\Pos\Infrastructure\Speedy\SpeedyReadClient;
use App\Module\Tenant\Domain\Entity\Tenant;

/** Zugangsdaten des Tenants → lesender Client des passenden Kassensystems. */
class PosClientFactory
{
    /** null = nichts oder unvollständig eingerichtet. */
    public function forTenant(Tenant $tenant): ?PosReadClientInterface
    {
        $creds = PosCredentials::fromStored($tenant->getPosConfig());

        return $creds !== null && $creds->isComplete() ? $this->forCredentials($creds) : null;
    }

    public function forCredentials(PosCredentials $creds): PosReadClientInterface
    {
        return match ($creds->provider) {
            'speedy' => new SpeedyReadClient($creds->accountName, $creds->accountPassword, $creds->apiKey),
            default  => throw new \DomainException('Dieses Kassensystem wird nicht unterstützt.'),
        };
    }
}
