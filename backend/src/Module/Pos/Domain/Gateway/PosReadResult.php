<?php

declare(strict_types=1);

namespace App\Module\Pos\Domain\Gateway;

/** Ergebnis eines lesenden Abrufs: bereits geprüfte Zeilen + neues Delta-Merkmal. */
final class PosReadResult
{
    /**
     * @param list<PosReceiptRow> $rows
     * @param int                 $returned Vom Server gelieferte Zeilen (inkl. verworfener)
     * @param int                 $skipped  Verworfene Zeilen (unvollständig/ungültig)
     */
    public function __construct(
        public readonly array $rows,
        public readonly string $cursor,
        public readonly int $returned,
        public readonly int $skipped,
    ) {}
}
