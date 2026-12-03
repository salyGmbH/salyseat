<?php

declare(strict_types=1);

namespace App\Module\Tour\Domain\Entity;

use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Tour\Infrastructure\Persistence\DoctrineTourSceneRepository;
use App\Module\Venue\Domain\Entity\Venue;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Ein Standpunkt des virtuellen 360°-Rundgangs (Street-View-Prinzip):
 * ein Panoramafoto (equirectangular, 2:1) + Pfeile zu anderen Standpunkten
 * desselben Venues.
 *
 * tenant_id wird zusätzlich zur venue_id geführt — es gibt keine automatische
 * Tenant-Filterung, und so kann jede Abfrage direkt auf den Mandanten scopen,
 * ohne über venues zu joinen.
 *
 * Blickrichtungen (yaw/pitch) sind in Radiant, wie sie der Viewer liefert:
 * yaw ∈ (-π, π] (0 = Bildmitte), pitch ∈ [-π/2, π/2] (0 = Horizont).
 */
#[ORM\Entity(repositoryClass: DoctrineTourSceneRepository::class)]
#[ORM\Table(name: 'tour_scenes')]
#[ORM\Index(name: 'idx_tour_scenes_tenant', columns: ['tenant_id'])]
#[ORM\Index(name: 'idx_tour_scenes_venue_pos', columns: ['venue_id', 'position'])]
class TourScene
{
    public const MAX_NAME  = 80;
    public const MAX_LINKS = 8;
    public const MAX_TABLE_MARKERS = 40;

    /** Nur selbst hochgeladene Dateien (TourImageStorage) — keine fremden URLs. */
    public const IMAGE_URL_PATTERN = '#^/uploads/tours/[0-9a-f-]{36}/[a-f0-9]{32}\.(?:jpg|webp)$#';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\ManyToOne(targetEntity: Venue::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Venue $venue;

    #[ORM\Column(length: 80)]
    private string $name;

    /** Panorama in voller Auflösung (für den Viewer). */
    #[ORM\Column(length: 255)]
    private string $imageUrl;

    /** Kleine Vorschau (Thumbnail-Leiste, Ladebild im Viewer). */
    #[ORM\Column(length: 255)]
    private string $previewUrl;

    #[ORM\Column]
    private int $position = 0;

    /** Einstiegspunkt des Rundgangs — höchstens einer pro Venue (TourSceneManager). */
    #[ORM\Column]
    private bool $isStart = false;

    #[ORM\Column]
    private float $initialYaw = 0.0;

    #[ORM\Column]
    private float $initialPitch = 0.0;

    /** @var list<array{target: string, yaw: float, pitch: float}> Pfeile zu anderen Standpunkten */
    #[ORM\Column(type: 'json')]
    private array $links = [];

    /**
     * Phase 2: Tische im Panorama (Gast kann im Rundgang einen Tisch wählen).
     * tableId = technische Tisch-ID aus venues.layout.tables[].id — NICHT die
     * angezeigte Tischnummer (displayNumber), die der Gastronom jederzeit
     * umbenennen kann. Ein Tisch darf in mehreren Standpunkten markiert sein
     * (von mehreren Seiten sichtbar), pro Standpunkt aber nur einmal.
     *
     * @var list<array{tableId: int, yaw: float, pitch: float}>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $tableMarkers = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Venue $venue, string $name, string $imageUrl, string $previewUrl, int $position)
    {
        $this->id        = Uuid::v7();
        $this->venue     = $venue;
        $this->tenant    = $venue->getTenant();
        $this->rename($name);
        foreach ([$imageUrl, $previewUrl] as $url) {
            if (!preg_match(self::IMAGE_URL_PATTERN, $url)) {
                throw new \DomainException('Ungültige Bilddatei für den Rundgang.');
            }
        }
        $this->imageUrl   = $imageUrl;
        $this->previewUrl = $previewUrl;
        $this->position   = $position;
        $this->createdAt  = new \DateTimeImmutable();
        $this->updatedAt  = $this->createdAt;
    }

    public function rename(string $name): void
    {
        $name = trim($name);
        if ($name === '') {
            throw new \DomainException('Bitte gib dem Standpunkt einen Namen.');
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            throw new \DomainException(sprintf('Der Name darf maximal %d Zeichen lang sein.', self::MAX_NAME));
        }
        $this->name = $name;
        $this->touch();
    }

    /** Startblick, wenn ein Gast diesen Standpunkt betritt. */
    public function setInitialView(float $yaw, float $pitch): void
    {
        $this->initialYaw   = self::normalizeYaw($yaw);
        $this->initialPitch = self::clampPitch($pitch);
        $this->touch();
    }

    /**
     * Ersetzt alle Pfeile. $validTargetIds = IDs der Standpunkte desselben Venues —
     * so kann kein Pfeil auf einen fremden Raum oder Mandanten zeigen.
     *
     * @param list<mixed>   $links
     * @param list<string>  $validTargetIds
     */
    public function setLinks(array $links, array $validTargetIds): void
    {
        if (count($links) > self::MAX_LINKS) {
            throw new \DomainException(sprintf('Pro Standpunkt sind maximal %d Pfeile möglich.', self::MAX_LINKS));
        }

        $self   = $this->id->toRfc4122();
        $result = [];
        $seen   = [];
        foreach ($links as $link) {
            if (!is_array($link) || !is_string($link['target'] ?? null)
                || !is_numeric($link['yaw'] ?? null) || !is_numeric($link['pitch'] ?? null)) {
                throw new \DomainException('Ungültiger Pfeil im Rundgang.');
            }
            $target = strtolower($link['target']);
            if ($target === $self) {
                throw new \DomainException('Ein Pfeil kann nicht auf denselben Standpunkt zeigen.');
            }
            if (!in_array($target, $validTargetIds, true)) {
                throw new \DomainException('Der Ziel-Standpunkt eines Pfeils existiert nicht (mehr).');
            }
            // Zwei Pfeile zum selben Ziel verwirren nur — der letzte gewinnt nicht still,
            // sondern es wird abgelehnt, damit das Admin-UI den Fehler sieht.
            if (isset($seen[$target])) {
                throw new \DomainException('Zu jedem Standpunkt ist nur ein Pfeil möglich.');
            }
            $seen[$target] = true;
            $result[] = [
                'target' => $target,
                'yaw'    => self::normalizeYaw((float) $link['yaw']),
                'pitch'  => self::clampPitch((float) $link['pitch']),
            ];
        }

        $this->links = $result;
        $this->touch();
    }

    /**
     * Ersetzt alle Tisch-Markierungen. $validTableIds = Tisch-IDs aus dem
     * Tischplan DIESES Raums — Tische anderer Räume sind nicht markierbar.
     *
     * @param list<mixed> $markers
     * @param list<int>   $validTableIds
     */
    public function setTableMarkers(array $markers, array $validTableIds): void
    {
        if (count($markers) > self::MAX_TABLE_MARKERS) {
            throw new \DomainException(sprintf('Pro Standpunkt sind maximal %d Tisch-Markierungen möglich.', self::MAX_TABLE_MARKERS));
        }

        $result = [];
        $seen   = [];
        foreach ($markers as $m) {
            if (!is_array($m) || !is_numeric($m['tableId'] ?? null)
                || !is_numeric($m['yaw'] ?? null) || !is_numeric($m['pitch'] ?? null)) {
                throw new \DomainException('Ungültige Tisch-Markierung im Rundgang.');
            }
            $tableId = (int) $m['tableId'];
            if (!in_array($tableId, $validTableIds, true)) {
                throw new \DomainException('Diesen Tisch gibt es im Tischplan dieses Raums nicht (mehr).');
            }
            if (isset($seen[$tableId])) {
                throw new \DomainException('Jeder Tisch kann pro Standpunkt nur einmal markiert werden.');
            }
            $seen[$tableId] = true;
            $result[] = [
                'tableId' => $tableId,
                'yaw'     => self::normalizeYaw((float) $m['yaw']),
                'pitch'   => self::clampPitch((float) $m['pitch']),
            ];
        }

        $this->tableMarkers = $result;
        $this->touch();
    }

    /**
     * Markierungen, deren Tisch es im aktuellen Tischplan noch gibt. Der Tischplan
     * wird unabhängig vom Rundgang gepflegt — ein gelöschter Tisch darf im Widget
     * nicht mehr anklickbar sein.
     *
     * @param list<int> $existingTableIds
     * @return list<array{tableId: int, yaw: float, pitch: float}>
     */
    public function getTableMarkersFor(array $existingTableIds): array
    {
        return array_values(array_filter(
            $this->getTableMarkers(),
            static fn (array $m) => in_array($m['tableId'], $existingTableIds, true),
        ));
    }

    /** Beim Löschen eines Standpunkts: Pfeile dorthin entfernen. */
    public function removeLinksTo(string $targetId): bool
    {
        $before      = count($this->links);
        $this->links = array_values(array_filter($this->links, static fn (array $l) => $l['target'] !== $targetId));
        if (count($this->links) !== $before) {
            $this->touch();

            return true;
        }

        return false;
    }

    public function markAsStart(bool $isStart): void
    {
        $this->isStart = $isStart;
        $this->touch();
    }

    public function moveTo(int $position): void
    {
        $this->position = max(0, $position);
        $this->touch();
    }

    private static function normalizeYaw(float $yaw): float
    {
        if (!is_finite($yaw)) {
            return 0.0;
        }
        $yaw = fmod($yaw, 2 * M_PI);
        if ($yaw > M_PI) {
            $yaw -= 2 * M_PI;
        } elseif ($yaw <= -M_PI) {
            $yaw += 2 * M_PI;
        }

        return round($yaw, 4);
    }

    private static function clampPitch(float $pitch): float
    {
        if (!is_finite($pitch)) {
            return 0.0;
        }

        return round(max(-M_PI / 2, min(M_PI / 2, $pitch)), 4);
    }

    private function touch(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): Uuid { return $this->id; }
    public function getTenant(): Tenant { return $this->tenant; }
    public function getVenue(): Venue { return $this->venue; }
    public function getName(): string { return $this->name; }
    public function getImageUrl(): string { return $this->imageUrl; }
    public function getPreviewUrl(): string { return $this->previewUrl; }
    public function getPosition(): int { return $this->position; }
    public function isStart(): bool { return $this->isStart; }
    public function getInitialYaw(): float { return $this->initialYaw; }
    public function getInitialPitch(): float { return $this->initialPitch; }
    /** @return list<array{target: string, yaw: float, pitch: float}> */
    public function getLinks(): array { return $this->links; }
    /** @return list<array{tableId: int, yaw: float, pitch: float}> */
    public function getTableMarkers(): array { return $this->tableMarkers ?? []; }
    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
}
