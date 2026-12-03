<?php

declare(strict_types=1);

namespace App\Module\Announcement\Domain\Entity;

use App\Module\Announcement\Infrastructure\Persistence\DoctrineAnnouncementRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * "What's new"-Eintrag der Plattform — vom Superadmin gepflegt, im Dashboard
 * aller aktiven Kunden angezeigt. Bewusst plattformweit (keine tenant_id).
 *
 * publishedAt = null → Entwurf (nur im Superadmin sichtbar).
 */
#[ORM\Entity(repositoryClass: DoctrineAnnouncementRepository::class)]
#[ORM\Table(name: 'announcements')]
#[ORM\Index(name: 'idx_announcements_published', columns: ['published_at'])]
class Announcement
{
    public const CATEGORIES = ['feature', 'improvement', 'info'];

    public const MAX_TITLE  = 140;
    public const MAX_BODY   = 4000;
    public const MAX_IMAGES = 4;

    /** Nur selbst hochgeladene Bilder (AnnouncementsController::uploadImage) — keine fremden URLs. */
    public const IMAGE_URL_PATTERN = '#^/uploads/announcements/[a-f0-9]{32}\.(?:jpg|png|webp|gif)$#';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: 140)]
    private string $title;

    #[ORM\Column(type: 'text')]
    private string $body;

    /** feature = Neue Funktion, improvement = Verbesserung, info = Hinweis */
    #[ORM\Column(length: 20)]
    private string $category;

    /** @var list<string>|null Bild-URLs in Anzeigereihenfolge (max. MAX_IMAGES) */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $images = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct(string $title, string $body, string $category)
    {
        $this->id        = Uuid::v7();
        $this->createdAt = new \DateTimeImmutable();
        $this->edit($title, $body, $category);
    }

    /** @throws \DomainException bei ungültigen Angaben */
    public function edit(string $title, string $body, string $category): void
    {
        $title = trim($title);
        $body  = trim(str_replace("\r\n", "\n", $body));

        if ($title === '' || mb_strlen($title) > self::MAX_TITLE) {
            throw new \DomainException(sprintf('Titel ist Pflicht (max. %d Zeichen).', self::MAX_TITLE));
        }
        if ($body === '' || mb_strlen($body) > self::MAX_BODY) {
            throw new \DomainException(sprintf('Text ist Pflicht (max. %d Zeichen).', self::MAX_BODY));
        }
        if (!in_array($category, self::CATEGORIES, true)) {
            throw new \DomainException('Unbekannte Kategorie.');
        }

        $this->title     = $title;
        $this->body      = $body;
        $this->category  = $category;
        $this->updatedAt = new \DateTimeImmutable();
    }

    /**
     * @param list<string> $urls
     * @throws \DomainException bei fremden/ungültigen URLs oder zu vielen Bildern
     */
    public function setImages(array $urls): void
    {
        $urls = array_values(array_unique(array_filter($urls, 'is_string')));
        if (count($urls) > self::MAX_IMAGES) {
            throw new \DomainException(sprintf('Maximal %d Bilder pro Neuigkeit.', self::MAX_IMAGES));
        }
        foreach ($urls as $url) {
            if (preg_match(self::IMAGE_URL_PATTERN, $url) !== 1) {
                throw new \DomainException('Ungültiges Bild — bitte erneut hochladen.');
            }
        }
        $this->images    = $urls !== [] ? $urls : null;
        $this->updatedAt = new \DateTimeImmutable();
    }

    /** @return list<string> */
    public function getImages(): array { return $this->images ?? []; }

    /** Veröffentlichen behält das ursprüngliche Datum, wenn schon einmal veröffentlicht. */
    public function publish(): void
    {
        $this->publishedAt ??= new \DateTimeImmutable();
        $this->updatedAt   = new \DateTimeImmutable();
    }

    public function unpublish(): void
    {
        $this->publishedAt = null;
        $this->updatedAt   = new \DateTimeImmutable();
    }

    public function getId(): Uuid                         { return $this->id; }
    public function getTitle(): string                    { return $this->title; }
    public function getBody(): string                     { return $this->body; }
    public function getCategory(): string                 { return $this->category; }
    public function getPublishedAt(): ?\DateTimeImmutable { return $this->publishedAt; }
    public function isPublished(): bool                   { return $this->publishedAt !== null; }
    public function getCreatedAt(): \DateTimeImmutable    { return $this->createdAt; }
    public function getUpdatedAt(): \DateTimeImmutable    { return $this->updatedAt; }
}
