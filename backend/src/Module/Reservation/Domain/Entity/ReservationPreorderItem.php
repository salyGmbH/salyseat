<?php

declare(strict_types=1);

namespace App\Module\Reservation\Domain\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Unverbindlicher Essenswunsch eines Gastes zu einer Reservierung — z. B.
 * "3× Wiener Schnitzel". Keine Bestellung, keine Zahlung: dient der Küche zur
 * Planung (Küchen-Übersicht im Raumplan) und dem Gast als Vorauswahl.
 *
 * Name/Rubrik/Preis werden zum Buchungszeitpunkt aus der Speisekarte
 * (tenant.uiSettings.speisekarteKonfiguration) denormalisiert (Snapshot) — wie
 * bei ReservationPackage: Spätere Änderungen an der Karte verfälschen die
 * Wünsche bestehender Reservierungen nicht. dish_id bleibt für die Summierung
 * pro Gericht erhalten.
 */
#[ORM\Entity]
#[ORM\Table(name: 'reservation_preorder_items')]
class ReservationPreorderItem
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Reservation::class, inversedBy: 'preorderItems')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Reservation $reservation;

    #[ORM\Column(length: 64)]
    private string $dishId;

    #[ORM\Column(length: 255)]
    private string $dishName;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $sectionTitle;

    /** Preis wie in der Speisekarte gepflegt (Freitext, z. B. "14,90") — nur zur Info. */
    #[ORM\Column(length: 32, nullable: true)]
    private ?string $price;

    #[ORM\Column]
    private int $quantity;

    public function __construct(
        Reservation $reservation,
        string $dishId,
        string $dishName,
        ?string $sectionTitle,
        ?string $price,
        int $quantity,
    ) {
        $this->id           = Uuid::v7();
        $this->reservation  = $reservation;
        $this->dishId       = $dishId;
        $this->dishName     = $dishName;
        $this->sectionTitle = $sectionTitle;
        $this->price        = $price;
        $this->quantity     = $quantity;
    }

    public function getId(): Uuid               { return $this->id; }
    public function getDishId(): string         { return $this->dishId; }
    public function getDishName(): string       { return $this->dishName; }
    public function getSectionTitle(): ?string  { return $this->sectionTitle; }
    public function getPrice(): ?string         { return $this->price; }
    public function getQuantity(): int          { return $this->quantity; }
}
