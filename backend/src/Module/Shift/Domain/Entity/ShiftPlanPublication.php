<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Entity;

use App\Module\Shift\Domain\Publication\ShiftPlanSnapshot;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Veröffentlichungsstand einer Planwoche (Entwurf → veröffentlicht).
 *
 * Eine Zeile pro Tenant und Woche (Montag). Fehlt sie, ist die Woche ein
 * Entwurf. Der Unique-Index fängt zwei gleichzeitige Erst-Veröffentlichungen
 * ab; spätere Veröffentlichungen sperren die Zeile (PESSIMISTIC_WRITE), damit
 * zwei parallele Klicks nicht beide denselben Unterschied mailen.
 */
#[ORM\Entity]
#[ORM\Table(name: 'shift_plan_publications')]
#[ORM\UniqueConstraint(name: 'uq_shift_pub_week', columns: ['tenant_id', 'week_start'])]
class ShiftPlanPublication
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $weekStart;

    #[ORM\Column]
    private \DateTimeImmutable $publishedAt;

    /** Anzeigename für "veröffentlicht von …" (Mitarbeiter oder Login-Konto) — Snapshot, kein FK. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $publishedBy;

    /** @var array<string, list<string>> s. ShiftPlanSnapshot::toArray() */
    #[ORM\Column(type: 'json')]
    private array $snapshot;

    public function __construct(Tenant $tenant, \DateTimeImmutable $weekStart, ShiftPlanSnapshot $snapshot, \DateTimeImmutable $at, ?string $publishedBy)
    {
        if ($weekStart->format('N') !== '1') {
            throw new \DomainException('Eine Planwoche beginnt immer am Montag.');
        }
        $this->id          = Uuid::v7();
        $this->tenant      = $tenant;
        $this->weekStart   = $weekStart->setTime(0, 0);
        $this->snapshot    = $snapshot->toArray();
        $this->publishedAt = $at;
        $this->publishedBy = $publishedBy;
    }

    public function getId(): Uuid                        { return $this->id; }
    public function getTenant(): Tenant                  { return $this->tenant; }
    public function getWeekStart(): \DateTimeImmutable   { return $this->weekStart; }
    public function getPublishedAt(): \DateTimeImmutable { return $this->publishedAt; }
    public function getPublishedBy(): ?string            { return $this->publishedBy; }
    public function getSnapshot(): ShiftPlanSnapshot     { return ShiftPlanSnapshot::fromArray($this->snapshot); }

    public function republish(ShiftPlanSnapshot $snapshot, \DateTimeImmutable $at, ?string $publishedBy): void
    {
        $this->snapshot    = $snapshot->toArray();
        $this->publishedAt = $at;
        $this->publishedBy = $publishedBy;
    }
}
