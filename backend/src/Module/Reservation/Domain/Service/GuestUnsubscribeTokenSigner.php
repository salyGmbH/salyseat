<?php

declare(strict_types=1);

namespace App\Module\Reservation\Domain\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Signiert Abmelde-Links für automatische Marketing-Mails (z.B. Rückgewinnungs-
 * Mail) zustandslos per HMAC — kein eigener, persistenter Token pro Gast nötig,
 * der Link bleibt einfach dauerhaft gültig (kein "Link bereits benutzt"-Fehler,
 * falls jemand eine alte Mail nochmal öffnet).
 */
final class GuestUnsubscribeTokenSigner
{
    public function __construct(
        #[Autowire(param: 'kernel.secret')]
        private readonly string $secret,
    ) {}

    public function sign(string $guestId): string
    {
        return hash_hmac('sha256', $guestId, $this->secret);
    }

    public function verify(string $guestId, string $signature): bool
    {
        return hash_equals($this->sign($guestId), $signature);
    }
}
