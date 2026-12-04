<?php

declare(strict_types=1);

namespace App\Module\Pos\Domain\Gateway;

use App\Module\Pos\Domain\Exception\PosException;

/**
 * Lesender Zugriff auf ein Kassensystem. Bewusst NUR Lesemethoden: wir
 * übernehmen Daten, schreiben aber nie etwas in die Kasse zurück. Neue
 * Methoden hier ebenfalls nur lesend anlegen.
 */
interface PosReadClientInterface
{
    /**
     * Belegköpfe (Verkaufsbelege) lesen, die sich seit $cursor geändert haben.
     *
     * @param string|null             $cursor     Vom Server geliefertes Delta-Merkmal aus dem
     *                                            letzten Aufruf (nie selbst erzeugen!); null = Erstabruf
     * @param \DateTimeImmutable|null $since      Nur beim Erstabruf: ältere Belege nicht holen
     * @param int                     $limit      Max. Zeilen pro Aufruf (Server-Grenze 500)
     *
     * @throws PosException
     */
    public function readReceipts(?string $cursor, ?\DateTimeImmutable $since, int $limit): PosReadResult;
}
