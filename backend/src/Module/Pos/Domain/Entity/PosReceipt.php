<?php

declare(strict_types=1);

namespace App\Module\Pos\Domain\Entity;

use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Aus der Kasse übernommener Belegkopf (nur Verkaufsbelege). Lokale Kopie,
 * nur lesend aus der Kasse befüllt — Schreibzugriffe laufen ausschließlich
 * über DoctrinePosReceiptRepository::upsert() (idempotent per
 * tenant + externalId, ältere Stände überschreiben nie neuere).
 *
 * Mapping dient vor allem dem Schema (Migrationen/Validierung); gelesen wird
 * per DBAL-Aggregat (Umsatz).
 */
#[ORM\Entity]
#[ORM\Table(name: 'pos_receipts')]
#[ORM\UniqueConstraint(name: 'uq_pos_receipt_external', columns: ['tenant_id', 'external_id'])]
#[ORM\Index(name: 'idx_pos_receipt_tenant_time', columns: ['tenant_id', 'receipt_at'])]
class PosReceipt
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    /** Beleg-ID in der Kasse (Speedy: ReceiptID, bigint → als String). */
    #[ORM\Column(length: 20)]
    private string $externalId;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $receiptNumber = null;

    /** 2 = offen, 3 = bezahlt, 4 = storniert, 5 = gelöscht (PosReceiptRow::STATUS_*) */
    #[ORM\Column(type: 'smallint')]
    private int $status;

    /** Ortszeit der Kasse */
    #[ORM\Column]
    private \DateTimeImmutable $receiptAt;

    #[ORM\Column]
    private \DateTimeImmutable $changedAtUtc;

    #[ORM\Column(type: 'decimal', precision: 13, scale: 4)]
    private string $amountNet;

    #[ORM\Column(type: 'decimal', precision: 13, scale: 4)]
    private string $amountGross;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $paymentMethod = null;

    /** Kunde/Tisch in der Kasse (Speedy: CustomerID) — Grundlage für spätere Tisch-Zuordnung. */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $posCustomerId = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $cashboxName = null;

    #[ORM\Column]
    private \DateTimeImmutable $syncedAt;

    private function __construct()
    {
        $this->id = Uuid::v7();
    }
}
