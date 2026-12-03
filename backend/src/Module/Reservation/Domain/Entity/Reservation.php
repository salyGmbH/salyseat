<?php

declare(strict_types=1);

namespace App\Module\Reservation\Domain\Entity;

use App\Module\Venue\Domain\Entity\Venue;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'reservations')]
#[ORM\Index(name: 'idx_reservations_venue_starts', columns: ['venue_id', 'starts_at'])]
#[ORM\Index(name: 'idx_reservations_venue_ends', columns: ['venue_id', 'ends_at'])]
#[ORM\Index(name: 'idx_reservations_payment_intent', columns: ['payment_intent_id'])]
#[ORM\HasLifecycleCallbacks]
class Reservation
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Venue $venue;

    /** Optional — wird gesetzt wenn der Gast bereits im Gästebuch existiert */
    #[ORM\ManyToOne(inversedBy: 'reservations')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Guest $guest = null;

    /** Öffentlicher Token für Gast-Links (Stornierung, Status) */
    #[ORM\Column(length: 64, unique: true)]
    private string $token;

    // Gast-Informationen (denormalisiert für einfachen Zugriff)
    #[ORM\Column(length: 255)]
    private string $guestName;

    /** Vorname — separat vom (Nach-)Namen; optional, da abhängig von den Pflichtfelder-Einstellungen im Widget. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $guestFirstName = null;

    #[ORM\Column(length: 255)]
    private string $guestEmail;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $guestPhone = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $guestNotes = null;

    /** Anlass der Reservierung (z. B. Geburtstag, Jubiläum) — optional, abhängig von den Pflichtfelder-Einstellungen. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $occasion = null;

    #[ORM\Column]
    private int $partySize;

    /** Anzahl gebuchter Kinderstühle — zählt gegen das online konfigurierte Limit pro Zeitfenster. */
    #[ORM\Column(options: ['default' => 0])]
    private int $kinderStuehle = 0;

    #[ORM\Column(nullable: true)]
    private ?int $tableNumber = null;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $tableIds = null;

    #[ORM\Column]
    private \DateTimeImmutable $startsAt;

    #[ORM\Column]
    private \DateTimeImmutable $endsAt;

    #[ORM\Column(length: 20, options: ['default' => 'pending'])]
    private string $status = ReservationStatus::PENDING;

    /** Internes Admin-Notizfeld */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $adminNotes = null;

    /** Stripe PaymentIntent ID — null wenn keine Zahlung erforderlich */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $paymentIntentId = null;

    /** Zahlungsstatus: null | 'pending' | 'authorized' | 'paid' | 'captured' | 'released' | 'failed' | 'refunded' */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $paymentStatus = null;

    /** Capture-Methode: null | 'automatic' (Sofortzahlung) | 'manual' (No-Show-Schutz) */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $paymentCaptureMethod = null;

    /**
     * War bei dieser Buchung eine No-Show-Kartenanzahlung erforderlich? Bei
     * Modus 'always' entspricht das 1:1 dem Tenant-Schalter noShowSchutzAktiv,
     * bei Modus 'risk_based' das Ergebnis von NoShowRiskScorer — hier dauerhaft
     * festgehalten, damit auch bei späteren Rückfragen ("warum musste ich
     * anzahlen?") nachvollziehbar bleibt, was zum Buchungszeitpunkt galt.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $depositRequired = false;

    /** Risiko-Score (0-100), der zur depositRequired-Entscheidung geführt hat — null wenn Modus 'always' war. */
    #[ORM\Column(type: 'smallint', nullable: true)]
    private ?int $depositRiskScore = null;

    /** Buchungskanal: 'online' | 'admin' | 'walk_in' */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $source = null;

    /** Zeitstempel wann die Erinnerungs-Mail versendet wurde (null = noch nicht gesendet) */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $reminderSentAt = null;

    /** Zeitstempel wann die Bewertungs-Anfrage versendet wurde (null = noch nicht gesendet) */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $reviewRequestSentAt = null;

    /** Externe Reservierungs-ID im Mews PMS (null = noch nicht synchronisiert) */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $mewsReservationId = null;

    /** PMS-Sync-Status: null | 'synced' | 'failed' */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $pmsSyncStatus = null;

    #[ORM\Column(name: 'hotel_room_number', length: 20, nullable: true)]
    private ?string $hotelRoomNumber = null;

    /**
     * Gewählte Packages (aus tenant.uiSettings.packages) mit Menge — nur
     * Kalkulationszwecke, keine Zahlung. Mehrere Packages pro Reservierung
     * möglich (z.B. 2× Bday Feier + 1× Aperitif bei 4 Personen).
     *
     * @var Collection<int, ReservationPackage>
     */
    #[ORM\OneToMany(mappedBy: 'reservation', targetEntity: ReservationPackage::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $packages;

    /**
     * Unverbindliche Essenswünsche aus dem Widget (Speisekarte, mit Menge) —
     * nur zur Planung der Küche, keine Bestellung/Zahlung.
     *
     * @var Collection<int, ReservationPreorderItem>
     */
    #[ORM\OneToMany(mappedBy: 'reservation', targetEntity: ReservationPreorderItem::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $preorderItems;

    /**
     * @deprecated Altbestand des früheren Audit-Trails ({employeeNumber, name, action, at}).
*/
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $staffActions = null;

    /**
     * Zeitpunkt, an dem die Reservierung in den Status "cleanup" gewechselt ist
     * (Gäste weg, Tisch wird gereinigt). Bezugspunkt für die Clean-up-Zeit —
     * updatedAt taugt dafür nicht, weil es bei jeder Änderung (z. B. Notiz
     * bearbeiten) neu gesetzt wird.
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $checkedOutAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(
        Venue $venue,
        string $guestName,
        string $guestEmail,
        int $partySize,
        \DateTimeImmutable $startsAt,
        \DateTimeImmutable $endsAt,
        ?string $guestPhone = null,
        ?string $guestNotes = null,
        ?string $guestFirstName = null,
        ?string $occasion = null,
        int $kinderStuehle = 0,
    ) {
        $this->id = Uuid::v7();
        $this->venue = $venue;
        $this->token = bin2hex(random_bytes(24));
        $this->guestName = $guestName;
        $this->guestFirstName = $guestFirstName;
        $this->guestEmail = $guestEmail;
        $this->guestPhone = $guestPhone;
        $this->guestNotes = $guestNotes;
        $this->occasion = $occasion;
        $this->partySize = $partySize;
        $this->kinderStuehle = $kinderStuehle;
        $this->startsAt = $startsAt;
        $this->endsAt = $endsAt;
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
        $this->packages  = new ArrayCollection();
        $this->preorderItems = new ArrayCollection();
    }

    #[ORM\PreUpdate]
    public function onPreUpdate(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function confirm(): void
    {
        $this->status = ReservationStatus::CONFIRMED;
    }

    public function cancel(): void
    {
        $this->status = ReservationStatus::CANCELLED;
    }

    public function markAsNoShow(): void
    {
        $this->status = ReservationStatus::NO_SHOW;
    }

    public function seat(): void
    {
        $this->status = ReservationStatus::SEATED;
        $this->checkedOutAt = null;
    }

    public function startCleanup(): void
    {
        // Nur beim ERSTEN Wechsel stempeln — ein wiederholter Aufruf (Doppelklick,
        // zweites Admin-Fenster) darf die Clean-up-Uhr nicht zurücksetzen.
        // Ebenso beim Rückgängigmachen von "Tisch frei" (completed → cleanup, Undo
        // im Admin): Der Gast ist weiterhin zum ursprünglichen Zeitpunkt gegangen,
        // die Clean-up-Uhr soll dort weiterlaufen statt neu bei 0 zu starten.
        $keepStamp = $this->checkedOutAt !== null
            && ($this->status === ReservationStatus::CLEANUP || $this->status === ReservationStatus::COMPLETED);
        if (!$keepStamp) {
            $this->checkedOutAt = new \DateTimeImmutable();
        }
        $this->status = ReservationStatus::CLEANUP;
    }

    public function complete(): void
    {
        $this->status = ReservationStatus::COMPLETED;
    }

    public function reopen(): void
    {
        $this->status = ReservationStatus::PENDING;
        $this->checkedOutAt = null;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }
    public function getVenue(): Venue
    {
        return $this->venue;
    }

    public function moveToVenue(Venue $venue): void
    {
        if ($venue->getId()->equals($this->venue->getId())) {
            return;
        }

        $this->venue = $venue;
        // Tischnummern gehören zum Layout des ALTEN Raums; im neuen Raum können sie
        // einen anderen (oder gar keinen) Tisch meinen. Zuweisung deshalb verwerfen —
        // ein Aufrufer, der im neuen Raum einen Tisch setzen will, tut das danach.
        $this->tableNumber = null;
        $this->tableIds    = null;
    }
    public function getToken(): string
    {
        return $this->token;
    }
    public function getGuestName(): string
    {
        return $this->guestName;
    }
    public function getGuestFirstName(): ?string
    {
        return $this->guestFirstName;
    }
    public function getGuestEmail(): string
    {
        return $this->guestEmail;
    }
    public function getGuestPhone(): ?string
    {
        return $this->guestPhone;
    }
    public function getGuestNotes(): ?string
    {
        return $this->guestNotes;
    }
    public function getOccasion(): ?string
    {
        return $this->occasion;
    }
    public function getPartySize(): int
    {
        return $this->partySize;
    }
    public function getKinderStuehle(): int
    {
        return $this->kinderStuehle;
    }
    public function getTableNumber(): ?int
    {
        return $this->tableNumber;
    }
    public function setTableNumber(?int $n): void
    {
        $this->tableNumber = $n;
    }

    public function getTableIds(): ?array
    {
        return $this->tableIds;
    }
    public function setTableIds(?array $ids): void
    {
        $this->tableIds = $ids;
    }
    public function getStartsAt(): \DateTimeImmutable
    {
        return $this->startsAt;
    }
    public function getEndsAt(): \DateTimeImmutable
    {
        return $this->endsAt;
    }
    public function getStatus(): string
    {
        return $this->status;
    }
    public function getAdminNotes(): ?string
    {
        return $this->adminNotes;
    }
    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getCheckedOutAt(): ?\DateTimeImmutable
    {
        return $this->checkedOutAt;
    }

    public function getGuest(): ?Guest
    {
        return $this->guest;
    }

    public function setGuest(?Guest $guest): void
    {
        $this->guest = $guest;
    }

    public function getReminderSentAt(): ?\DateTimeImmutable
    {
        return $this->reminderSentAt;
    }

    public function markReminderSent(): void
    {
        $this->reminderSentAt = new \DateTimeImmutable();
    }

    public function getReviewRequestSentAt(): ?\DateTimeImmutable
    {
        return $this->reviewRequestSentAt;
    }

    public function markReviewRequestSent(): void
    {
        $this->reviewRequestSentAt = new \DateTimeImmutable();
    }

    public function updateDetails(
        ?string $guestName,
        ?int $partySize,
        ?\DateTimeImmutable $startsAt,
        ?\DateTimeImmutable $endsAt,
        ?string $guestPhone,
        ?string $guestNotes,
        ?string $guestFirstName = null,
        ?string $occasion = null,
        ?int $kinderStuehle = null,
    ): void {
        if ($guestName !== null) {
            $this->guestName = $guestName;
        }
        if ($partySize !== null) {
            $this->partySize = $partySize;
        }
        if ($kinderStuehle !== null) {
            $this->kinderStuehle = $kinderStuehle;
        }
        if ($startsAt !== null) {
            $this->startsAt = $startsAt;
        }
        if ($endsAt !== null) {
            $this->endsAt = $endsAt;
        }
        if ($guestPhone !== null) {
            $this->guestPhone = $guestPhone !== '' ? $guestPhone : null;
        }
        if ($guestNotes !== null) {
            $this->guestNotes = $guestNotes !== '' ? $guestNotes : null;
        }
        if ($guestFirstName !== null) {
            $this->guestFirstName = $guestFirstName !== '' ? $guestFirstName : null;
        }
        if ($occasion !== null) {
            $this->occasion = $occasion !== '' ? $occasion : null;
        }
    }

    public function getPaymentIntentId(): ?string      { return $this->paymentIntentId;      }
    public function getPaymentStatus(): ?string        { return $this->paymentStatus;         }
    public function getPaymentCaptureMethod(): ?string { return $this->paymentCaptureMethod;  }
    public function isDepositRequired(): bool          { return $this->depositRequired;       }
    public function getDepositRiskScore(): ?int        { return $this->depositRiskScore;      }

    public function setDepositRequired(bool $required, ?int $riskScore = null): void
    {
        $this->depositRequired  = $required;
        $this->depositRiskScore = $riskScore;
    }

    public function setPaymentIntent(string $intentId, string $captureMethod = 'automatic'): void
    {
        $this->paymentIntentId      = $intentId;
        $this->paymentCaptureMethod = $captureMethod;
        // Immer 'pending': Ein angelegter PaymentIntent heißt NOCH NICHT, dass der
        // Gast seine Karte bestätigt hat. Früher stand bei manueller Erfassung
        // sofort 'authorized' — auch wenn der Gast das Kartenformular nie
        // abgeschickt hat; der Admin sah dann eine "autorisierte Zahlung", die es
        // nicht gab. 'authorized' setzt erst der Stripe-Webhook
        // (payment_intent.amount_capturable_updated), 'paid' der Webhook
        // payment_intent.succeeded.
        $this->paymentStatus        = 'pending';
    }

    public function markPaymentPaid(): void      { $this->paymentStatus = 'paid';       }
    public function markPaymentAuthorized(): void { $this->paymentStatus = 'authorized'; }
    public function markPaymentCaptured(): void   { $this->paymentStatus = 'captured';   }
    public function markPaymentReleased(): void   { $this->paymentStatus = 'released';   }
    public function markPaymentFailed(): void     { $this->paymentStatus = 'failed';     }
    public function markPaymentRefunded(): void   { $this->paymentStatus = 'refunded';   }

    public function getSource(): ?string { return $this->source; }
    public function setSource(?string $source): void { $this->source = $source; }

    public function getMewsReservationId(): ?string { return $this->mewsReservationId; }
    public function getHotelRoomNumber(): ?string   { return $this->hotelRoomNumber;    }
    public function setHotelRoomNumber(?string $n): void { $this->hotelRoomNumber = $n; }

    public function getPmsSyncStatus(): ?string     { return $this->pmsSyncStatus;     }

    /** @return Collection<int, ReservationPackage> */
    public function getPackages(): Collection
    {
        return $this->packages;
    }

    public function addPackage(string $packageId, string $packageName, ?int $pricePerPerson, int $quantity): void
    {
        $this->packages->add(new ReservationPackage($this, $packageId, $packageName, $pricePerPerson, $quantity));
    }

    /** @return Collection<int, ReservationPreorderItem> */
    public function getPreorderItems(): Collection
    {
        return $this->preorderItems;
    }

    public function addPreorderItem(string $dishId, string $dishName, ?string $sectionTitle, ?string $price, int $quantity): void
    {
        $this->preorderItems->add(new ReservationPreorderItem($this, $dishId, $dishName, $sectionTitle, $price, $quantity));
    }

    public function getStaffActions(): ?array { return $this->staffActions; }

    public function setPmsSyncStatus(string $status, ?string $mewsReservationId = null): void
    {
        $this->pmsSyncStatus = $status;
        if ($mewsReservationId !== null) {
            $this->mewsReservationId = $mewsReservationId;
        }
    }

    public function isPending(): bool
    {
        return $this->status === ReservationStatus::PENDING;
    }
    public function isConfirmed(): bool
    {
        return $this->status === ReservationStatus::CONFIRMED;
    }
    public function isCancelled(): bool
    {
        return $this->status === ReservationStatus::CANCELLED;
    }
}
