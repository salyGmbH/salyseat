<?php

declare(strict_types=1);

namespace App\Module\Reservation\Domain\Entity;

use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Ein Gast der mindestens einmal bei einem Tenant gebucht hat.
 * Wird automatisch beim ersten Buchen angelegt bzw. per E-Mail gefunden.
 *
 * Ermöglicht:
 * - Stammkunden-Erkennung ("Herr Müller war schon 5x bei uns")
 * - Interne Notizen pro Gast ("Vegetarier", "Fenstertisch bevorzugt")
 * - Sperrliste (No-Show-Kandidaten)
 */
#[ORM\Entity]
#[ORM\Table(name: 'guests')]
#[ORM\UniqueConstraint(name: 'uq_guest_tenant_email', columns: ['tenant_id', 'email'])]
#[ORM\HasLifecycleCallbacks]
class Guest
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    /**
     * Guests gehören zu einem Tenant — nicht global.
     * Gleiche E-Mail kann bei zwei verschiedenen Tenants als unterschiedlicher Gast existieren.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(length: 255)]
    private string $email;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $phone = null;

    /** Interne Notizen des Tenants über diesen Gast — nicht für den Gast sichtbar */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $internalNotes = null;

    /**
     * Gesperrte Gäste können keine neuen Reservierungen mehr machen.
     * Typischer Grund: wiederholte No-Shows.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $blocked = false;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $blockedReason = null;

    /**
     * Hat der Gast automatischen Marketing-Mails (z.B. Rückgewinnungs-Mail)
     * widersprochen? Rechtliche Grundlage für diese Mails ist die
     * Bestandskundenausnahme (§7 Abs. 3 UWG) — die verlangt ausdrücklich,
     * dass der Empfänger jederzeit kostenfrei widersprechen kann. Kann sowohl
     * vom Gast selbst (Abmelde-Link in der Mail) als auch vom Tenant manuell
     * (Kundenverwaltung) gesetzt werden.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $marketingOptOut = false;

    /** Gesamtanzahl der Reservierungen dieses Gastes (denormalisiert für Performance) */
    #[ORM\Column(options: ['default' => 0])]
    private int $totalReservations = 0;

    /** Anzahl der No-Shows (denormalisiert für schnellen Zugriff) */
    #[ORM\Column(options: ['default' => 0])]
    private int $noShowCount = 0;

    /** Gesamtumsatz in Cent (denormalisiert, wird bei Reservierungsabschluss erhöht) */
    #[ORM\Column(options: ['default' => 0])]
    private int $totalRevenueCents = 0;

    /** Geburtstag des Gastes (nur Datum, kein Uhrzeit) */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $birthday = null;

    /** Jahrestag / Hochzeitstag */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $weddingDate = null;

    /** Anzahl der durch den Gast stornierten Reservierungen (denormalisiert) */
    #[ORM\Column(options: ['default' => 0])]
    private int $cancellationCount = 0;

    /** Datum des letzten abgeschlossenen oder No-Show-Besuchs (denormalisiert) */
    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastVisitAt = null;

    /** Wann zuletzt eine automatische Rückgewinnungs-Mail versendet wurde — verhindert Mehrfachversand (Cooldown). */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $lastWinBackEmailSentAt = null;

    /** Allergien & Unverträglichkeiten (freitext) */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $allergies = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /** Zugewiesene Gasttyp-Keys (z. B. ['vip', 'regular']) */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $gasttypen = null;

    /** Zugewiesene Hinweis-Keys (z. B. ['allergy', 'birthday']) */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $hinweise = null;

    /** Ausgewählte Allergen-Keys aus den Tenant-Einstellungen */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $allergene = null;

    /** Interne Erinnerungen des Tenants für diesen Gast */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $reminders = null;

    /** @var Collection<int, Reservation> */
    #[ORM\OneToMany(mappedBy: 'guest', targetEntity: Reservation::class)]
    private Collection $reservations;

    public function __construct(Tenant $tenant, string $name, string $email)
    {
        $this->id = Uuid::v7();
        $this->tenant = $tenant;
        $this->name = $name;
        $this->email = strtolower(trim($email));
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
        $this->reservations = new ArrayCollection();
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }
    public function getTenant(): Tenant
    {
        return $this->tenant;
    }
    public function getName(): string
    {
        return $this->name;
    }
    public function getEmail(): string
    {
        return $this->email;
    }
    public function getPhone(): ?string
    {
        return $this->phone;
    }
    public function getInternalNotes(): ?string
    {
        return $this->internalNotes;
    }
    public function isBlocked(): bool
    {
        return $this->blocked;
    }
    public function getBlockedReason(): ?string
    {
        return $this->blockedReason;
    }
    public function isMarketingOptOut(): bool
    {
        return $this->marketingOptOut;
    }
    public function setMarketingOptOut(bool $optOut): void
    {
        $this->marketingOptOut = $optOut;
    }
    public function getTotalReservations(): int
    {
        return $this->totalReservations;
    }
    public function getNoShowCount(): int
    {
        return $this->noShowCount;
    }
    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
    public function getReservations(): Collection
    {
        return $this->reservations;
    }

    /** Zeigt wie zuverlässig der Gast ist (0-100%) */
    public function getReliabilityScore(): int
    {
        if ($this->totalReservations === 0) {
            return 100;
        }

        return (int) round((1 - $this->noShowCount / $this->totalReservations) * 100);
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }
    public function setPhone(?string $phone): void
    {
        $this->phone = $phone;
    }
    public function setEmail(string $email): void
    {
        $this->email = strtolower(trim($email));
    }
    public function setInternalNotes(?string $notes): void
    {
        $this->internalNotes = $notes;
    }

    public function getGasttypen(): array
    {
        return $this->gasttypen ?? [];
    }

    public function setGasttypen(array $keys): void
    {
        $this->gasttypen = array_values($keys);
    }

    public function getHinweise(): array
    {
        return $this->hinweise ?? [];
    }

    public function setHinweise(array $keys): void
    {
        $this->hinweise = array_values($keys);
    }

    public function getAllergene(): array
    {
        return $this->allergene ?? [];
    }

    public function setAllergene(array $keys): void
    {
        $this->allergene = array_values($keys);
    }

    public function getReminders(): array
    {
        return $this->reminders ?? [];
    }

    public function addReminder(array $reminder): void
    {
        $list = $this->reminders ?? [];
        $list[] = $reminder;
        $this->reminders = $list;
    }

    public function removeReminder(string $id): void
    {
        $this->reminders = array_values(
            array_filter($this->reminders ?? [], fn (array $r) => $r['id'] !== $id)
        );
    }

    public function dismissReminder(string $id): void
    {
        $this->reminders = array_map(
            fn (array $r) => $r['id'] === $id ? array_merge($r, ['dismissed' => true]) : $r,
            $this->reminders ?? []
        );
    }

    public function block(string $reason): void
    {
        $this->blocked = true;
        $this->blockedReason = $reason;
    }

    public function unblock(): void
    {
        $this->blocked = false;
        $this->blockedReason = null;
    }

    public function incrementReservations(): void
    {
        $this->totalReservations++;
    }

    public function incrementNoShows(): void
    {
        $this->noShowCount++;
    }

    /** Rücknahme einer irrtümlichen No-Show-Markierung (Reservierung wird wieder geöffnet). */
    public function decrementNoShows(): void
    {
        $this->noShowCount = max(0, $this->noShowCount - 1);
    }

    public function getTotalRevenueCents(): int
    {
        return $this->totalRevenueCents;
    }

    public function addRevenueCents(int $cents): void
    {
        $this->totalRevenueCents += $cents;
    }

    public function getBirthday(): ?\DateTimeImmutable
    {
        return $this->birthday;
    }

    public function setBirthday(?\DateTimeImmutable $birthday): void
    {
        $this->birthday = $birthday;
    }

    public function getWeddingDate(): ?\DateTimeImmutable
    {
        return $this->weddingDate;
    }

    public function setWeddingDate(?\DateTimeImmutable $weddingDate): void
    {
        $this->weddingDate = $weddingDate;
    }

    public function getCancellationCount(): int
    {
        return $this->cancellationCount;
    }

    public function incrementCancellations(): void
    {
        $this->cancellationCount++;
    }

    public function getLastVisitAt(): ?\DateTimeImmutable
    {
        return $this->lastVisitAt;
    }

    public function updateLastVisitAt(\DateTimeImmutable $date): void
    {
        if ($this->lastVisitAt === null || $date > $this->lastVisitAt) {
            $this->lastVisitAt = $date;
        }
    }

    public function getLastWinBackEmailSentAt(): ?\DateTimeImmutable
    {
        return $this->lastWinBackEmailSentAt;
    }

    public function markWinBackEmailSent(\DateTimeImmutable $at): void
    {
        $this->lastWinBackEmailSentAt = $at;
    }

    public function getAllergies(): ?string
    {
        return $this->allergies;
    }

    public function setAllergies(?string $allergies): void
    {
        $this->allergies = $allergies !== '' ? $allergies : null;
    }

    /** Stornierungsrate in Prozent (0-100) */
    public function getCancellationRate(): int
    {
        if ($this->totalReservations === 0) {
            return 0;
        }

        return (int) round($this->cancellationCount / $this->totalReservations * 100);
    }
}
