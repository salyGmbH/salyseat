<?php

declare(strict_types=1);

namespace App\Module\Announcement\Infrastructure\Persistence;

use App\Module\Announcement\Domain\Entity\Announcement;
use App\Module\Announcement\Domain\Entity\AnnouncementDismissal;
use App\Module\Announcement\Domain\Repository\AnnouncementRepositoryInterface;
use App\Module\User\Domain\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/** @extends ServiceEntityRepository<Announcement> */
class DoctrineAnnouncementRepository extends ServiceEntityRepository implements AnnouncementRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Announcement::class);
    }

    public function save(Announcement $announcement): void
    {
        $this->getEntityManager()->persist($announcement);
        $this->getEntityManager()->flush();
    }

    public function delete(Announcement $announcement): void
    {
        $this->getEntityManager()->remove($announcement);
        $this->getEntityManager()->flush();
    }

    public function findById(Uuid $id): ?Announcement
    {
        return $this->find($id);
    }

    public function findAllForManagement(): array
    {
        // Entwürfe (published_at NULL) oben, danach nach Veröffentlichung.
        return $this->createQueryBuilder('a')
            ->addSelect('CASE WHEN a.publishedAt IS NULL THEN 0 ELSE 1 END AS HIDDEN draftFirst')
            ->orderBy('draftFirst', 'ASC')
            ->addOrderBy('a.publishedAt', 'DESC')
            ->addOrderBy('a.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findVisibleFor(User $user, int $limit = 5): array
    {
        return $this->createQueryBuilder('a')
            ->where('a.publishedAt IS NOT NULL')
            ->andWhere('a.publishedAt <= :now')
            ->andWhere('NOT EXISTS (
                SELECT 1 FROM ' . AnnouncementDismissal::class . ' d
                 WHERE d.announcement = a AND d.user = :user
            )')
            ->setParameter('now', new \DateTimeImmutable())
            // UUID mit explizitem Typ — sonst bindet Doctrine Text gegen BINARY(16).
            ->setParameter('user', $user->getId(), UuidType::NAME)
            ->orderBy('a.publishedAt', 'DESC')
            ->setMaxResults(max(1, min($limit, 20)))
            ->getQuery()
            ->getResult();
    }

    public function findPublishedWithReadState(User $user, int $limit = 50): array
    {
        /** @var Announcement[] $items */
        $items = $this->createQueryBuilder('a')
            ->where('a.publishedAt IS NOT NULL')
            ->andWhere('a.publishedAt <= :now')
            ->setParameter('now', new \DateTimeImmutable())
            ->orderBy('a.publishedAt', 'DESC')
            ->setMaxResults(max(1, min($limit, 100)))
            ->getQuery()
            ->getResult();

        if ($items === []) {
            return [];
        }

        // Gelesen-Status in EINER Abfrage für alle Einträge.
        $readIds = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT announcement_id FROM announcement_dismissals WHERE user_id = :u',
            ['u' => $user->getId()->toBinary()],
            ['u' => ParameterType::BINARY],
        );
        $read = array_flip(array_map(static fn ($bin) => Uuid::fromBinary($bin)->toRfc4122(), $readIds));

        return array_map(static fn (Announcement $a) => [
            'announcement' => $a,
            'read'         => isset($read[$a->getId()->toRfc4122()]),
        ], $items);
    }

    public function dismiss(Announcement $announcement, User $user): void
    {
        // INSERT IGNORE über den Unique-Index statt Lesen+Schreiben — Doppelklick
        // oder zwei Tabs dürfen keinen Constraint-Fehler auslösen.
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT IGNORE INTO announcement_dismissals (id, announcement_id, user_id, dismissed_at) VALUES (:id, :a, :u, NOW())',
            [
                'id' => Uuid::v7()->toBinary(),
                'a'  => $announcement->getId()->toBinary(),
                'u'  => $user->getId()->toBinary(),
            ],
            ['id' => ParameterType::BINARY, 'a' => ParameterType::BINARY, 'u' => ParameterType::BINARY],
        );
    }

    public function undismiss(Announcement $announcement, User $user): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM announcement_dismissals WHERE announcement_id = :a AND user_id = :u',
            ['a' => $announcement->getId()->toBinary(), 'u' => $user->getId()->toBinary()],
            ['a' => ParameterType::BINARY, 'u' => ParameterType::BINARY],
        );
    }
}
