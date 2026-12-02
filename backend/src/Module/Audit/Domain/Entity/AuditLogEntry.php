<?php

declare(strict_types=1);

namespace App\Module\Audit\Domain\Entity;

use App\Module\Audit\Infrastructure\Persistence\DoctrineAuditLogRepository;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Ein Eintrag im zentralen Audit-Trail: "wer hat wann was an welchem Objekt gemacht".
 *
 * Bewusst append-only (keine Setter): ein Protokoll, das sich nachträglich
 * ändern lässt, taugt nicht zur Nachvollziehbarkeit.
 *
 * Mitarbeiter- und User-Angaben werden als Snapshot gespeichert (Nummer + Name
 * bzw. ID + Anzeigename), nicht als Fremdschlüssel: Wird ein Mitarbeiter
 * umbenannt, deaktiviert oder gelöscht, muss die Historie trotzdem zeigen, wer
 * es damals war — und das Löschen eines Users darf keine Protokollzeilen
 * mitreißen.
 *
 * Hinweis: Die Mitarbeiter-ID-Abfrage ist keine Authentifizierung (wer eine
 * gültige Nummer kennt, kann sie eintippen). Belastbar ist nur der eingeloggte
 * User (user_id) — deshalb wird er immer mitgeschrieben.
 */
#[ORM\Entity(repositoryClass: DoctrineAuditLogRepository::class)]
#[ORM\Table(name: 'audit_log')]
// Verlauf eines Objekts (Reservierungs-Detail) — chronologisch.
#[ORM\Index(name: 'idx_audit_entity', columns: ['tenant_id', 'entity_type', 'entity_id', 'created_at'])]
// Tagesprotokoll / "was hat Mitarbeiter X gemacht".
#[ORM\Index(name: 'idx_audit_tenant_created', columns: ['tenant_id', 'created_at'])]
// Filter nach Bezugszeitraum (Schichtplanung: Aktivität der angezeigten Woche).
#[ORM\Index(name: 'idx_audit_subject', columns: ['tenant_id', 'entity_type', 'subject_from'])]
class AuditLogEntry
{
    public const ENTITY_RESERVATION = 'reservation';
    public const ENTITY_VOUCHER     = 'voucher';
    // Mandantenweite Einstellungen: entity_id = Tenant-ID (es gibt genau ein Objekt pro Tenant).
    public const ENTITY_PACKAGES      = 'packages';
    public const ENTITY_OPENING_HOURS = 'opening_hours';
    public const ENTITY_SHIFT_PLAN    = 'shift_plan';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\Column(length: 40)]
    private string $entityType;

    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $entityId;

    #[ORM\Column(length: 40)]
    private string $action;

    #[ORM\Column(type: 'smallint', nullable: true, options: ['unsigned' => true])]
    private ?int $employeeNumber;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $staffName;

    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?Uuid $userId;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $userLabel;

    /** Feldänderungen, z. B. ['party_size' => ['from' => 2, 'to' => 4]] */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $changes;

    /**
     * Optionaler Bezugszeitraum — das Datum, auf das sich die Änderung bezieht
     * (z. B. Schicht am 09.10., "Vorwoche kopiert" → Zielwoche). Nicht der
     * Zeitpunkt der Änderung (das ist createdAt).
     */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $subjectFrom;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $subjectTo;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        Tenant $tenant,
        string $entityType,
        Uuid $entityId,
        string $action,
        ?int $employeeNumber,
        ?string $staffName,
        ?Uuid $userId,
        ?string $userLabel,
        ?array $changes = null,
        ?\DateTimeImmutable $subjectFrom = null,
        ?\DateTimeImmutable $subjectTo = null,
    ) {
        $this->id             = Uuid::v7();
        $this->tenant         = $tenant;
        $this->entityType     = $entityType;
        $this->entityId       = $entityId;
        $this->action         = $action;
        $this->employeeNumber = $employeeNumber;
        $this->staffName      = $staffName;
        $this->userId         = $userId;
        $this->userLabel      = $userLabel;
        $this->changes        = $changes !== [] ? $changes : null;
        $this->subjectFrom    = $subjectFrom;
        $this->subjectTo      = $subjectTo ?? $subjectFrom;
        $this->createdAt      = new \DateTimeImmutable();
    }

    public function getId(): Uuid                    { return $this->id; }
    public function getTenant(): Tenant              { return $this->tenant; }
    public function getEntityType(): string          { return $this->entityType; }
    public function getEntityId(): Uuid              { return $this->entityId; }
    public function getAction(): string              { return $this->action; }
    public function getEmployeeNumber(): ?int        { return $this->employeeNumber; }
    public function getStaffName(): ?string          { return $this->staffName; }
    public function getUserId(): ?Uuid               { return $this->userId; }
    public function getUserLabel(): ?string          { return $this->userLabel; }
    public function getChanges(): ?array             { return $this->changes; }
    public function getSubjectFrom(): ?\DateTimeImmutable { return $this->subjectFrom; }
    public function getSubjectTo(): ?\DateTimeImmutable   { return $this->subjectTo; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
