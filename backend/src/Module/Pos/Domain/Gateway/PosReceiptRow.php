<?php

declare(strict_types=1);

namespace App\Module\Pos\Domain\Gateway;

/**
 * Ein Belegkopf aus der Kasse, anbieterneutral. Beträge als Dezimal-String
 * (nie float — Rundungsfehler), IDs als String (Speedy-IDs haben bis zu 20
 * Stellen und passen nicht sicher in PHP-int/float).
 */
final class PosReceiptRow
{
    public const STATUS_OPEN      = 2;
    public const STATUS_PAID      = 3;
    public const STATUS_CANCELLED = 4;
    public const STATUS_DELETED   = 5;

    public function __construct(
        public readonly string $externalId,
        public readonly ?string $receiptNumber,
        public readonly int $status,
        /** Ortszeit der Kasse (Speedy: ReceiptDateTime) */
        public readonly \DateTimeImmutable $receiptAt,
        public readonly \DateTimeImmutable $changedAtUtc,
        public readonly string $amountNet,
        public readonly string $amountGross,
        public readonly ?string $paymentMethod,
        /** Kunde/Tisch in der Kasse — Tische sind in Speedy "Kunden" */
        public readonly ?string $posCustomerId,
        public readonly ?string $cashboxName,
    ) {}
}
