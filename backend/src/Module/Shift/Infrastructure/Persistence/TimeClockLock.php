<?php

declare(strict_types=1);

namespace App\Module\Shift\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;

/**
 * MySQL Named Lock pro Mitarbeiter für alle Schreibvorgänge an der Stempeluhr
 * (Ein-/Auschecken, Pause, automatisches Beenden, Korrektur). Andere
 * Mitarbeiter bleiben parallel bedienbar.
 *
 * Der Name stand vorher dreimal kopiert im ShiftPlanController — mit dem
 * Auto-Beenden (Hintergrund-Job) kommt ein weiterer Schreiber dazu, der
 * zwingend DENSELBEN Namen verwenden muss, sonst überholt er ein gleichzeitiges
 * echtes Auschecken. Deshalb jetzt an einer Stelle.
 *
 * Einschränkung wie beim Buchungs-Lock: an die DB-Verbindung gebunden, nicht
 * Replica-/Proxy-übergreifend sicher (s. CLAUDE.md).
 */
final class TimeClockLock
{
    public function __construct(private readonly Connection $dbal) {}

    /** MySQL erlaubt max. 64 Zeichen — zwei volle UUIDs passen nicht, daher gehasht. */
    public static function nameFor(string $tenantId, string $employeeId): string
    {
        return 'time_clock:' . substr(sha1($tenantId . ':' . $employeeId), 0, 16);
    }

    public function acquire(string $tenantId, string $employeeId, int $timeoutSeconds = 5): bool
    {
        return (int) $this->dbal->fetchOne('SELECT GET_LOCK(?, ?)', [self::nameFor($tenantId, $employeeId), $timeoutSeconds]) === 1;
    }

    public function release(string $tenantId, string $employeeId): void
    {
        $this->dbal->executeStatement('SELECT RELEASE_LOCK(?)', [self::nameFor($tenantId, $employeeId)]);
    }
}
