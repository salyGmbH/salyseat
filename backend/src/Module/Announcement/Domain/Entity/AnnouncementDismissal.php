<?php

declare(strict_types=1);

namespace App\Module\Announcement\Domain\Entity;

use App\Module\User\Domain\Entity\User;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Ein Admin-User hat einen "What's new"-Eintrag als gelesen markiert —
 * pro User (nicht pro Gerät), damit er auf allen Geräten verschwindet.
 */
#[ORM\Entity]
#[ORM\Table(name: 'announcement_dismissals')]
#[ORM\UniqueConstraint(name: 'uq_announcement_dismissal', columns: ['announcement_id', 'user_id'])]
class AnnouncementDismissal
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Announcement::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Announcement $announcement;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column]
    private \DateTimeImmutable $dismissedAt;

    public function __construct(Announcement $announcement, User $user)
    {
        $this->id           = Uuid::v7();
        $this->announcement = $announcement;
        $this->user         = $user;
        $this->dismissedAt  = new \DateTimeImmutable();
    }
}
