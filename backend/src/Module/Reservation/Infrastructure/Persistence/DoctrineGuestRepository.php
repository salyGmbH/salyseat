<?php

declare(strict_types=1);

namespace App\Module\Reservation\Infrastructure\Persistence;

use App\Module\Reservation\Domain\Entity\Guest;
use App\Module\Reservation\Domain\Repository\GuestRepositoryInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

class DoctrineGuestRepository extends ServiceEntityRepository implements GuestRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Guest::class);
    }

    public function findById(Uuid $id): ?Guest
    {
        return $this->findOneBy(['id' => $id]);
    }

    public function findByTenantAndEmail(Uuid $tenantId, string $email): ?Guest
    {
        return $this->createQueryBuilder('g')
            ->where('IDENTITY(g.tenant) = :tenantId')
            ->andWhere('g.email = :email')
            ->setParameter('tenantId', $tenantId->toBinary())
            ->setParameter('email', strtolower(trim($email)))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Gäste eines Tenants zu vielen E-Mails auf einmal (Gäste-Import) — in
     * Paketen, damit die IN-Liste bei 10.000 Adressen nicht ausufert.
     *
     * @param list<string> $emails bereits kleingeschrieben
     * @return array<string, Guest> E-Mail → Gast
     */
    public function findByTenantAndEmails(Uuid $tenantId, array $emails): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($emails)), 1000) as $chunk) {
            $guests = $this->createQueryBuilder('g')
                ->where('IDENTITY(g.tenant) = :tenantId')
                ->andWhere('g.email IN (:emails)')
                ->setParameter('tenantId', $tenantId->toBinary())
                ->setParameter('emails', $chunk)
                ->getQuery()
                ->getResult();
            foreach ($guests as $g) {
                $found[$g->getEmail()] = $g;
            }
        }
        return $found;
    }

    public function listByTenant(Uuid $tenantId, ?string $search, int $limit, int $offset): array
    {
        $qb = $this->createQueryBuilder('g')
            ->where('IDENTITY(g.tenant) = :tenantId')
            ->setParameter('tenantId', $tenantId->toBinary())
            ->orderBy('g.name', 'ASC')
            // ID als Tiebreaker: Ohne eindeutige Reihenfolge darf MySQL Gäste mit
            // gleichem (oder leerem) Namen pro Abfrage anders anordnen — beim
            // seitenweisen Laden (offset) käme dann ein Gast doppelt, ein anderer nie.
            ->addOrderBy('g.id', 'ASC')
            ->setMaxResults($limit)
            ->setFirstResult($offset);

        if ($search !== null && $search !== '') {
            // Name UND E-Mail nur matchen, wenn der Suchbegriff am ANFANG
            // steht — nicht irgendwo mittendrin. "g.name" enthält "Vorname
            // Nachname" als ein Feld, daher zwei Varianten: Treffer ganz am
            // Anfang des Felds ODER direkt nach einem Leerzeichen (z.B.
            // Nachname). Bei der E-Mail reicht der Anfang der Adresse, sonst
            // matchen kurze Buchstabenfolgen wie "la" auch mitten in
            // "lila@lila.wee" oder "angela@linse-beck.de". Die Telefonnummer
            // wird an beliebiger Stelle gematcht, da Nutzer Nummern oft ohne
            // führende Vorwahl/Leerzeichen eingeben.
            $qb->andWhere('g.name LIKE :searchStart OR g.name LIKE :searchWord OR g.email LIKE :searchStart OR g.phone LIKE :searchAny')
               ->setParameter('searchStart', $search . '%')
               ->setParameter('searchWord', '% ' . $search . '%')
               ->setParameter('searchAny', '%' . $search . '%');
        }

        return $qb->getQuery()->getResult();
    }

    public function countByTenant(Uuid $tenantId, ?string $search): int
    {
        $qb = $this->createQueryBuilder('g')
            ->select('COUNT(g.id)')
            ->where('IDENTITY(g.tenant) = :tenantId')
            ->setParameter('tenantId', $tenantId->toBinary());

        if ($search !== null && $search !== '') {
            // Gleiche Logik wie in listByTenant() — muss synchron bleiben,
            // sonst weicht die Trefferzahl (Pagination) vom Ergebnis ab.
            $qb->andWhere('g.name LIKE :searchStart OR g.name LIKE :searchWord OR g.email LIKE :searchStart OR g.phone LIKE :searchAny')
               ->setParameter('searchStart', $search . '%')
               ->setParameter('searchWord', '% ' . $search . '%')
               ->setParameter('searchAny', '%' . $search . '%');
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function findAllByTenant(Uuid $tenantId): array
    {
        return $this->createQueryBuilder('g')
            ->where('IDENTITY(g.tenant) = :tenantId')
            ->setParameter('tenantId', $tenantId->toBinary())
            ->getQuery()
            ->getResult();
    }

    public function save(Guest $guest): void
    {
        $this->getEntityManager()->persist($guest);
        $this->getEntityManager()->flush();
    }
}
