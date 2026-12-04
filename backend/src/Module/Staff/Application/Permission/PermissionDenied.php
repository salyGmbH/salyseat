<?php

declare(strict_types=1);

namespace App\Module\Staff\Application\Permission;

/** Fehlende Berechtigung — Meldung wird im Frontend direkt angezeigt. */
final class PermissionDenied extends \DomainException
{
    public static function notIdentified(): self
    {
        return new self('Bitte zuerst mit deiner Mitarbeiter-ID anmelden.');
    }

    public static function missing(string $what): self
    {
        return new self(sprintf('Dafür fehlt dir die Berechtigung (%s). Ein Admin kann sie unter Einstellungen → Rechte freigeben.', $what));
    }
}
