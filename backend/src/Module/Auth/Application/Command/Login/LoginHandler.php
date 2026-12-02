<?php

declare(strict_types=1);

namespace App\Module\Auth\Application\Command\Login;

use App\Module\Auth\Application\Dto\LoginResponse;
use App\Module\User\Domain\Entity\User;
use App\Module\User\Domain\Repository\UserRepositoryInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

final class LoginHandler
{
    private const DEFAULT_INACTIVITY_TTL = 3600;       // 1 Stunde Inaktivitäts-Timeout (Standard)
    public const JWT_TTL                = 30 * 86400;  // 30 Tage hartes JWT-Limit

    public function __construct(
        private readonly UserRepositoryInterface     $users,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly JWTTokenManagerInterface    $jwtManager,
    ) {}

    public function __invoke(LoginCommand $command): LoginResponse
    {
        $user = $this->users->findByEmail($command->email);

        if ($user === null) {
            // Gleiche Rechenzeit wie bei einem existierenden Konto: ohne diesen
            // Hash antwortet ein unbekannter Login Millisekunden schneller als ein
            // bekannter mit falschem Passwort, und man kann so gültige E-Mail-
            // Adressen herausfinden.
            $this->hasher->hashPassword(new User('unbekannt@invalid.example'), $command->plainPassword);

            throw new BadCredentialsException('Ungültige Zugangsdaten.');
        }

        if (!$this->hasher->isPasswordValid($user, $command->plainPassword)) {
            throw new BadCredentialsException('Ungültige Zugangsdaten.');
        }

        // Erst NACH korrektem Passwort prüfen, damit ein deaktiviertes Konto nicht
        // für Unbefugte erkennbar ist. Für bereits ausgestellte Tokens greift
        // derselbe Check im TenantActiveUserChecker der Firewall.
        if ($user->getTenant() !== null && !$user->getTenant()->isActive()) {
            throw new \DomainException('Dieses Konto ist deaktiviert. Bitte wende dich an den Support.');
        }

        // Inaktivitäts-Timeout aus Tenant-Settings lesen (= wann bei Nicht-Bedienung ausloggen)
        $inactivityTtl = self::DEFAULT_INACTIVITY_TTL;
        $tenant        = $user->getTenant();
        if ($tenant !== null) {
            $settings = $tenant->getUiSettings() ?? [];
            if (isset($settings['sessionTtlSeconds']) && is_int($settings['sessionTtlSeconds']) && $settings['sessionTtlSeconds'] > 0) {
                $inactivityTtl = $settings['sessionTtlSeconds'];
            }
        }

        // JWT läuft immer nach 30 Tagen ab (hartes Limit) — unabhängig vom Inaktivitäts-Timeout
        $token = $this->jwtManager->createFromPayload($user, [
            'exp' => time() + self::JWT_TTL,
        ]);

        $addons = array_values($tenant?->getUiSettings()['addons'] ?? []);

        return new LoginResponse(
            token:                $token,
            expiresIn:            self::JWT_TTL,
            inactivityTtlSeconds: $inactivityTtl,
            email:                $user->getEmail(),
            roles:                $user->getRoles(),
            tenantId:             $tenant?->getId()->toRfc4122(),
            plan:                 $tenant?->getPlan() ?? 'tisch',
            addons:               $addons,
        );
    }
}
