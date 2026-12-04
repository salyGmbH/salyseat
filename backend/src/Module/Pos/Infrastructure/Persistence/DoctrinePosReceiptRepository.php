<?php

declare(strict_types=1);

namespace App\Module\Pos\Infrastructure\Persistence;

use App\Module\Pos\Domain\Gateway\PosReceiptRow;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * Lokale Kopie der Kassenbelege. DBAL statt ORM: Sync schreibt bis zu 500
 * Zeilen pro Seite — ein Upsert pro Zeile ohne Unit-of-Work ist schneller und
 * idempotent (dieselbe Seite zweimal = gleiches Ergebnis).
 */
final class DoctrinePosReceiptRepository
{
    public function __construct(private readonly Connection $db) {}

    /**
     * @param list<PosReceiptRow> $rows
     * @return int Anzahl geschriebener Zeilen
     */
    public function upsert(string $tenantId, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        return $this->db->transactional(function (Connection $db) use ($tenantId, $rows, $now): int {
            $n = 0;
            foreach ($rows as $r) {
                // Nur überschreiben, wenn der gelieferte Stand nicht älter ist —
                // Seiten können sich bei Wiederholung überschneiden.
                $db->executeStatement(
                    "INSERT INTO pos_receipts
                        (id, tenant_id, external_id, receipt_number, status, receipt_at, changed_at_utc,
                         amount_net, amount_gross, payment_method, pos_customer_id, cashbox_name, synced_at)
                     VALUES (UNHEX(REPLACE(?, '-', '')), UNHEX(REPLACE(?, '-', '')), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE
                        receipt_number  = IF(VALUES(changed_at_utc) >= changed_at_utc, VALUES(receipt_number),  receipt_number),
                        status          = IF(VALUES(changed_at_utc) >= changed_at_utc, VALUES(status),          status),
                        receipt_at      = IF(VALUES(changed_at_utc) >= changed_at_utc, VALUES(receipt_at),      receipt_at),
                        amount_net      = IF(VALUES(changed_at_utc) >= changed_at_utc, VALUES(amount_net),      amount_net),
                        amount_gross    = IF(VALUES(changed_at_utc) >= changed_at_utc, VALUES(amount_gross),    amount_gross),
                        payment_method  = IF(VALUES(changed_at_utc) >= changed_at_utc, VALUES(payment_method),  payment_method),
                        pos_customer_id = IF(VALUES(changed_at_utc) >= changed_at_utc, VALUES(pos_customer_id), pos_customer_id),
                        cashbox_name    = IF(VALUES(changed_at_utc) >= changed_at_utc, VALUES(cashbox_name),    cashbox_name),
                        synced_at       = VALUES(synced_at),
                        changed_at_utc  = GREATEST(changed_at_utc, VALUES(changed_at_utc))",
                    [
                        (string) Uuid::v7(), $tenantId, $r->externalId, $r->receiptNumber, $r->status,
                        $r->receiptAt->format('Y-m-d H:i:s'), $r->changedAtUtc->format('Y-m-d H:i:s'),
                        $r->amountNet, $r->amountGross, $r->paymentMethod, $r->posCustomerId, $r->cashboxName, $now,
                    ],
                );
                $n++;
            }

            return $n;
        });
    }

    /**
     * Umsatz (brutto) bezahlter Verkaufsbelege im Zeitraum [from, to) —
     * Ortszeit der Kasse. Offene, stornierte und gelöschte Belege zählen nicht.
     */
    public function paidGrossBetween(string $tenantId, \DateTimeImmutable $from, \DateTimeImmutable $to): string
    {
        $sum = $this->db->fetchOne(
            "SELECT COALESCE(SUM(amount_gross), 0)
               FROM pos_receipts
              WHERE tenant_id = UNHEX(REPLACE(?, '-', ''))
                AND status = ?
                AND receipt_at >= ? AND receipt_at < ?",
            [$tenantId, PosReceiptRow::STATUS_PAID, $from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')],
        );

        return (string) $sum;
    }

    public function countForTenant(string $tenantId): int
    {
        return (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM pos_receipts WHERE tenant_id = UNHEX(REPLACE(?, '-', ''))",
            [$tenantId],
        );
    }

    /** Bei Kontowechsel: Belege des alten Kassenkontos gehören nicht mehr dazu. */
    public function deleteForTenant(string $tenantId): void
    {
        $this->db->executeStatement(
            "DELETE FROM pos_receipts WHERE tenant_id = UNHEX(REPLACE(?, '-', ''))",
            [$tenantId],
        );
    }
}
