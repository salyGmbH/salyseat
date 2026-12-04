<?php

declare(strict_types=1);

namespace App\Module\Pos\Domain\Exception;

/**
 * Kassensystem lehnt die Zugangsdaten ab (HTTP 401/403). Erneutes Probieren
 * ändert daran nichts und würde beim Anbieter nur als Missbrauch auffallen —
 * der Sync pausiert, bis die Zugangsdaten neu gespeichert oder erfolgreich
 * getestet wurden.
 */
final class PosAuthException extends PosException
{
}
