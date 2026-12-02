<?php

declare(strict_types=1);

namespace App\Api\Security;

use App\Module\User\Domain\Entity\User;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTAuthenticatedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/**
 * Lehnt JWTs ab, die VOR der letzten Passwortänderung des Nutzers ausgestellt
 * wurden.
 *
 * Es gibt keine Refresh-Tokens und keine Session-Tabelle — ein JWT gilt bis zu
 * 30 Tage stateless. Ohne diesen Check bliebe nach einem Passwort-Reset jede
 * bereits offene Sitzung (z. B. eines Angreifers, der das alte Passwort kannte)
 * weiter gültig. Der User wird ohnehin vom Provider geladen, der Check kostet
 * also keine zusätzliche Datenbankabfrage.
 *
 * Wirft eine AuthenticationException → Lexik antwortet mit 401; die Frontends
 * loggen bei 401 aus.
 */
final class PasswordChangedJwtListener
{
    #[AsEventListener(event: 'lexik_jwt_authentication.on_jwt_authenticated')]
    public function __invoke(JWTAuthenticatedEvent $event): void
    {
        $user = $event->getToken()->getUser();
        if (!$user instanceof User) {
            return;
        }

        $changedAt = $user->getPasswordChangedAt();
        if ($changedAt === null) {
            return;
        }

        // Fehlt `iat` (nicht von uns ausgestellt), schlägt der Vergleich fehl → abgelehnt.
        $issuedAt = $event->getPayload()['iat'] ?? 0;
        if ((int) $issuedAt < $changedAt->getTimestamp()) {
            throw new CustomUserMessageAuthenticationException('Das Passwort wurde geändert. Bitte melde dich neu an.');
        }
    }
}
