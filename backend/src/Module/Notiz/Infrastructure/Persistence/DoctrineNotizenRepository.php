<?php

declare(strict_types=1);

namespace App\Module\Notiz\Infrastructure\Persistence;

use App\Module\Notiz\Domain\Entity\Notiz;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

class DoctrineNotizenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Notiz::class);
    }

    /**
     * Eine Query für alles. Vorher holte diese Methode per DBAL nur die IDs und
     * lud danach jede Notiz einzeln über den EntityManager — eine Abfrage pro
     * Notiz. Weil `createdBy` zudem lazy ist, kam beim Serialisieren nochmal
     * eine pro Notiz dazu: bei 200 Notizen rund 400 Queries für eine Liste.
     * Das `addSelect('u')` zieht den Ersteller gleich mit.
     *
     * `$from`/`$to` grenzen den Kalenderzeitraum ein (beide inklusive,
     * "YYYY-MM-DD"). Ohne sie liefert die Methode weiterhin den kompletten
     * Bestand des Tenants — den braucht die Notizenseite für die Punkte im
     * Kalender. Das Float-Panel interessiert dagegen nur der laufende Tag, und
     * es lädt nach jeder Änderung neu: dort wäre "alles" nach einem Jahr
     * Betrieb ein vierstelliger Zeilenzähler für eine Handvoll Einträge.
     *
     * Die Einschränkung nutzt denselben Index wie die Sortierung
     * (IDX_notizen_tenant_date) — tenant_id und date stehen darin in genau
     * dieser Reihenfolge.
     *
     * @return Notiz[]
     */
    public function findByTenant(Tenant $tenant, ?string $from = null, ?string $to = null): array
    {
        $qb = $this->createQueryBuilder('n')
            ->addSelect('u')
            // COALESCE als verstecktes Sortierfeld: MySQL stellt NULL in einer
            // ASC-Sortierung nach vorn, ganztägige Notizen sollen aber ans Ende
            // des Tages — dieselbe Reihenfolge wie im alten IFNULL(time,'99:99').
            ->addSelect("COALESCE(n.time, '99:99') AS HIDDEN sortTime")
            ->leftJoin('n.createdBy', 'u')
            ->where('n.tenant = :tenant')
            // Die UUID einzeln und mit explizitem Typ statt des Tenant-Objekts:
            // die Vorgängerfassung übergab die Entity, Doctrine band deren Uuid
            // daraufhin als Text ("019dac28-9d63-…") gegen eine BINARY(16)-
            // Spalte. Das wirft keinen Fehler, sondern liefert still null
            // Treffer — die Notizenseite stand leer da, während alle Zeilen
            // unverändert in der Tabelle lagen. Der Rest des Projekts
            // (ShiftPlanController) übergibt den Tenant überall genau so.
            ->setParameter('tenant', $tenant->getId(), UuidType::NAME)
            ->orderBy('n.date', 'ASC')
            ->addOrderBy('sortTime', 'ASC');

        // Zwei getrennte Bedingungen statt eines BETWEEN: so lässt sich auch
        // nur eine Grenze angeben, etwa "ab heute, offenes Ende".
        if ($from !== null) {
            $qb->andWhere('n.date >= :from')->setParameter('from', $from);
        }

        if ($to !== null) {
            $qb->andWhere('n.date <= :to')->setParameter('to', $to);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Nur die Tage, an denen überhaupt eine Notiz hängt — ohne Entities, ohne
     * Ersteller, ohne Text. Genau das braucht der Kalender auf der Notizenseite
     * für seine Punkte, und nur deshalb musste die Seite bisher den kompletten
     * Bestand des Tenants laden. DISTINCT drückt das Ergebnis auf höchstens ein
     * Datum pro Tag zusammen: bei drei Jahren Betrieb gut tausend kurze
     * Strings statt tausender vollständiger Notizen.
     *
     * Die Abfrage läuft allein auf dem Index (tenant_id, date) — MySQL muss
     * dafür keine Zeile der Tabelle selbst anfassen.
     *
     * `$onlyOpen` schränkt auf Tage mit mindestens einer unerledigten Notiz
     * ein. Damit färbt der Kalender vergangene Tage rot, an denen noch etwas
     * offen ist. Bewusst ein Parameter derselben Methode statt einer zweiten,
     * fast identischen: der Unterschied ist genau ein AND.
     *
     * @return string[] "YYYY-MM-DD", aufsteigend
     */
    public function findDatesByTenant(Tenant $tenant, bool $onlyOpen = false): array
    {
        $qb = $this->createQueryBuilder('n')
            ->select('DISTINCT n.date AS date')
            ->where('n.tenant = :tenant')
            // Typ explizit — siehe die Begründung in findByTenant().
            ->setParameter('tenant', $tenant->getId(), UuidType::NAME)
            ->orderBy('n.date', 'ASC');

        if ($onlyOpen) {
            $qb->andWhere('n.done = false');
        }

        $rows = $qb->getQuery()->getScalarResult();
        
        return array_column($rows, 'date');
    }

    /** Tenant-Bedingung bleibt Teil der Abfrage: eine fremde ID darf nicht
     *  einmal als "gefunden, aber nicht erlaubt" durchschlagen. */
    public function findByIdAndTenant(Uuid $id, Tenant $tenant): ?Notiz
    {
        return $this->createQueryBuilder('n')
            ->addSelect('u')
            ->leftJoin('n.createdBy', 'u')
            ->where('n.id = :id')
            ->andWhere('n.tenant = :tenant')
            ->setParameter('id', $id, UuidType::NAME)
            // Typ explizit — siehe die Begründung in findByTenant(). Ohne ihn
            // fand auch diese Abfrage nichts: Bearbeiten, Abhaken und Löschen
            // antworteten mit 404 "Notiz nicht gefunden".
            ->setParameter('tenant', $tenant->getId(), UuidType::NAME)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function save(Notiz $notiz): void
    {
        $em = $this->getEntityManager();
        $em->persist($notiz);
        $em->flush();
    }

    public function delete(Notiz $notiz): void
    {
        $em = $this->getEntityManager();
        $em->remove($notiz);
        $em->flush();
    }
}
