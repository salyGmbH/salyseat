<?php

declare(strict_types=1);

namespace App\Module\Announcement\Domain\Repository;

use App\Module\Announcement\Domain\Entity\Announcement;
use App\Module\User\Domain\Entity\User;
use Symfony\Component\Uid\Uuid;

interface AnnouncementRepositoryInterface
{
    public function save(Announcement $announcement): void;

    public function delete(Announcement $announcement): void;

    public function findById(Uuid $id): ?Announcement;

    /** @return Announcement[] alle (inkl. Entwürfe), neueste zuerst — für den Superadmin */
    public function findAllForManagement(): array;

    /** @return Announcement[] veröffentlichte, die der User noch nicht ausgeblendet hat, neueste zuerst */
    public function findVisibleFor(User $user, int $limit = 5): array;

    /**
     * Archiv: alle veröffentlichten Einträge (auch bereits gelesene), neueste zuerst.
     *
     * @return list<array{announcement: Announcement, read: bool}>
     */
    public function findPublishedWithReadState(User $user, int $limit = 50): array;

    /** "Als ungelesen markieren" — idempotent, fehlender Eintrag ist kein Fehler. */
    public function undismiss(Announcement $announcement, User $user): void;

    /** Idempotent: zweimal "gelesen" erzeugt keinen Fehler. */
    public function dismiss(Announcement $announcement, User $user): void;
}
