<?php

declare(strict_types=1);

namespace App\Module\Voucher\Domain\Entity;

use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Voucher\Infrastructure\Persistence\DoctrineVoucherRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: DoctrineVoucherRepository::class)]
#[ORM\Table(name: 'vouchers')]
#[ORM\HasLifecycleCallbacks]
class Voucher
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\Column(length: 20)]
    private string $code;

    /**
     * Zufalls-Token für den Zahlungs-Rückkanal (Stripe-Metadata + Status-Abfrage
     * durchs Widget) — analog zum Reservation::$token-Pattern. Bei bestehenden
     * (Alt-)Gutscheinen ohne Kartenzahlung bleibt das Feld leer, deshalb nullable
     * mit Unique-Index statt NOT NULL (MySQL erlaubt mehrere NULLs in einem
     * Unique-Index).
     */
    #[ORM\Column(length: 64, unique: true, nullable: true)]
    private ?string $token = null;

    /** Stripe PaymentIntent-ID — nur gesetzt, wenn per Karte bezahlt wird. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $paymentIntentId = null;

    /** In Euro (z.B. 50.00 = 50 €) */
    #[ORM\Column(type: 'decimal', precision: 10, scale: 2)]
    private string $amount;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 2)]
    private string $remainingAmount;

    #[ORM\Column(length: 255)]
    private string $buyerName;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $buyerEmail = null;

    #[ORM\Column(length: 255)]
    private string $recipientName;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $recipientEmail = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $message = null;

    /** pending_payment | active | redeemed | expired */
    #[ORM\Column(length: 20, options: ['default' => 'active'])]
    private string $status = 'active';

    /**
     * Schutz gegen Lost-Updates bei (Teil-)Einlösung: zwei nahezu gleichzeitige
     * Einlösungen desselben Gutscheins (z.B. an zwei Kassen) dürfen sich nicht
     * gegenseitig überschreiben. Doctrine prüft die Version bei jedem flush()
     * und wirft eine OptimisticLockException, wenn der Datensatz inzwischen von
     * woanders verändert wurde.
     */
    #[ORM\Version]
    #[ORM\Column(type: 'integer')]
    private int $version = 1;

    /** email | post | post_shipped */
    #[ORM\Column(length: 20, options: ['default' => 'email'])]
    private string $deliveryMethod = 'email';

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $postalAddress = null;

    /**
     * Teilmenge von ['recipient','buyer'] — wer eine Bestätigungs-Mail bekommen
     * soll. Muss auf der Entity gespeichert werden (statt nur im Request
     * gelesen zu werden), weil bei Stripe-Zahlungen zwischen /purchase und dem
     * tatsächlichen Mail-Versand durch den Webhook Zeit vergeht und die
     * ursprünglichen Request-Daten dann nicht mehr vorliegen.
     *
     * @var string[]
     */
    #[ORM\Column(type: 'json')]
    private array $notifyEmailTo = ['recipient'];

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $redeemedAt = null;

    public function __construct(
        Tenant $tenant,
        string $code,
        float  $amount,
        string $buyerName,
        string $recipientName,
        \DateTimeImmutable $expiresAt,
    ) {
        $this->id              = Uuid::v7();
        $this->tenant          = $tenant;
        $this->code            = strtoupper($code);
        $this->amount          = (string) $amount;
        $this->remainingAmount = (string) $amount;
        $this->buyerName       = $buyerName;
        $this->recipientName   = $recipientName;
        $this->expiresAt       = $expiresAt;
        $this->createdAt       = new \DateTimeImmutable();
    }

    /**
     * Löst einen (Teil-)Betrag gegen den Restbetrag ein — z.B. Gast hat einen
     * 50€-Gutschein, isst für 20€, danach bleiben 30€ als Restbetrag stehen und
     * der Status bleibt 'active'. Erst wenn der Restbetrag auf 0 fällt, wechselt
     * der Status auf 'redeemed'. redeemedAt wird bei jeder Teileinlösung
     * aktualisiert (zeigt "zuletzt eingelöst am").
     */
    public function redeemPartial(float $amount): void
    {
        $amount = round($amount, 2);
        if ($amount <= 0.0) {
            throw new \DomainException('Der Einlösebetrag muss größer als 0 sein.');
        }
        if ($amount > (float) $this->remainingAmount + 0.001) {
            throw new \DomainException('Der Einlösebetrag darf den Restbetrag nicht übersteigen.');
        }

        $remaining = round((float) $this->remainingAmount - $amount, 2);
        $this->remainingAmount = number_format(max(0.0, $remaining), 2, '.', '');
        $this->redeemedAt      = new \DateTimeImmutable();

        if ($remaining <= 0.0) {
            $this->status = 'redeemed';
        }
    }

    /**
     * Markiert den Gutschein als „wartet auf Zahlungsbestätigung" — wird direkt
     * nach dem Anlegen aufgerufen, wenn der Kauf über Stripe abgewickelt wird.
     * Erst der signaturgeprüfte Stripe-Webhook (siehe StripeWebhookController)
     * schaltet den Gutschein per activateAfterPayment() scharf. Solange er in
     * diesem Status ist, ist er nicht einlösbar und taucht nicht in der
     * Admin-Übersicht auf (siehe DoctrineVoucherRepository::findByTenant).
     */
    public function markPendingPayment(string $token): void
    {
        $this->status = 'pending_payment';
        $this->token  = $token;
    }

    public function setPaymentIntent(string $intentId): void
    {
        $this->paymentIntentId = $intentId;
    }

    /**
     * Wird ausschließlich vom Stripe-Webhook bei payment_intent.succeeded
     * aufgerufen. Gibt false zurück, wenn der Gutschein bereits aktiviert wurde
     * (Webhook kann laut Stripe-Doku mehrfach zugestellt werden) — der Aufrufer
     * darf dann keine zweite Bestätigungs-Mail verschicken.
     */
    public function activateAfterPayment(): bool
    {
        if ($this->status !== 'pending_payment') {
            return false;
        }
        $this->status = 'active';
        return true;
    }

    /**
     * Prüft, ob der Gutschein sein Ablaufdatum überschritten hat und noch als
     * 'active' geführt wird, und setzt den Status in diesem Fall auf 'expired'.
     * Wird nirgends automatisch per Cron ausgeführt, sondern lazy bei jedem
     * Lesezugriff (list/lookup/redeem) aufgerufen — der Aufrufer muss bei
     * Rückgabewert true selbst speichern. Bereits eingelöste Gutscheine bleiben
     * 'redeemed', auch wenn ihr Ablaufdatum inzwischen verstrichen ist.
     */
    public function refreshExpiryStatus(): bool
    {
        if ($this->status === 'active' && $this->expiresAt < new \DateTimeImmutable('today')) {
            $this->status = 'expired';
            return true;
        }
        return false;
    }

    public function getId(): Uuid                       { return $this->id; }
    public function getTenant(): Tenant                 { return $this->tenant; }
    public function getToken(): ?string                 { return $this->token; }
    public function getPaymentIntentId(): ?string       { return $this->paymentIntentId; }
    public function getCode(): string                   { return $this->code; }
    public function getAmount(): float                  { return (float) $this->amount; }
    public function getRemainingAmount(): float         { return (float) $this->remainingAmount; }
    public function getBuyerName(): string              { return $this->buyerName; }
    public function getBuyerEmail(): ?string            { return $this->buyerEmail; }
    public function getRecipientName(): string          { return $this->recipientName; }
    public function getRecipientEmail(): ?string        { return $this->recipientEmail; }
    public function getMessage(): ?string               { return $this->message; }
    public function getStatus(): string                 { return $this->status; }
    public function getExpiresAt(): \DateTimeImmutable  { return $this->expiresAt; }
    public function getCreatedAt(): \DateTimeImmutable  { return $this->createdAt; }
    public function getRedeemedAt(): ?\DateTimeImmutable { return $this->redeemedAt; }

    public function getDeliveryMethod(): string          { return $this->deliveryMethod; }
    public function getPostalAddress(): ?array           { return $this->postalAddress; }
    /** @return string[] */
    public function getNotifyEmailTo(): array            { return $this->notifyEmailTo; }

    public function setBuyerEmail(?string $v): void            { $this->buyerEmail = $v; }
    public function setRecipientEmail(?string $v): void        { $this->recipientEmail = $v; }
    public function setMessage(?string $v): void               { $this->message = $v; }
    public function setDeliveryMethod(string $v): void         { $this->deliveryMethod = $v; }
    public function setPostalAddress(?array $v): void          { $this->postalAddress = $v; }
    /** @param string[] $v */
    public function setNotifyEmailTo(array $v): void            { $this->notifyEmailTo = array_values(array_intersect($v, ['recipient', 'buyer'])) ?: ['recipient']; }
}
