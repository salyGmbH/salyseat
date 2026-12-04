<?php

declare(strict_types=1);

namespace App\Module\Pos\Domain\Exception;

/**
 * Antwort entspricht nicht der dokumentierten Struktur (kein JSON, fehlendes
 * syncData/lastSyncDateTimes, unerwarteter HTTP-Status). Meist eine geänderte
 * API beim Anbieter — wird wie ein vorübergehender Fehler mit Backoff behandelt,
 * aber als Error geloggt, damit es auffällt.
 */
final class PosProtocolException extends PosException
{
}
