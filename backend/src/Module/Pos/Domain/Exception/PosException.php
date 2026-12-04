<?php

declare(strict_types=1);

namespace App\Module\Pos\Domain\Exception;

/**
 * Basis aller Fehler beim Lesen aus dem Kassensystem. Die Unterklassen
 * entscheiden, wie der Sync reagiert — siehe PosSyncState:
 *  - PosAuthException:      Zugangsdaten abgelehnt → Sync pausieren (kein Retry!)
 *  - PosTransientException: Netz/Timeout/5xx/429  → später erneut (Backoff)
 *  - PosProtocolException:  Antwort unverständlich → später erneut (Backoff) + Log
 *
 * Meldungen sind bereinigt (keine Zugangsdaten) und dürfen geloggt und im
 * Admin angezeigt werden.
 */
abstract class PosException extends \RuntimeException
{
}
