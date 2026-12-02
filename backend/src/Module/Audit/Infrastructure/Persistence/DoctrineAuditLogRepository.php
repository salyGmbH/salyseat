<?php

declare(strict_types=1);

namespace App\Module\Audit\Infrastructure\Persistence;

use App\Module\Audit\Domain\Entity\AuditLogEntry;
use App\Module\Audit\Domain\Repository\AuditLogRepositoryInterface;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/** @extends ServiceEntityRepository<AuditLogEntry> */
class DoctrineAuditLogRepository extends ServiceEntityRepository implements AuditLogRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuditLogEntry::class);
    }

    public function save(AuditLogEntry $entry): void
    {
        $this->getEntityManager()->persist($entry);
        $this->getEntityManager()->flush();
    }

    public function findForEntity(
        Tenant $tenant,
        string $entityType,
        Uuid $entityId,
        int $limit = 100,
        ?\DateTimeImmutable $subjectFrom = null,
        ?\DateTimeImmutable $subjectTo = null,
    ): array {
        $qb = $this->createQueryBuilder('a')
            ->where('a.tenant = :tenant')
            ->andWhere('a.entityType = :type')
            ->andWhere('a.entityId = :entityId')
            // UUIDs mit explizitem Typ binden — sonst vergleicht Doctrine Text
            // gegen die BINARY(16)-Spalte und findet still nichts.
            ->setParameter('tenant', $tenant->getId(), UuidType::NAME)
            ->setParameter('type', $entityType)
            ->setParameter('entityId', $entityId, UuidType::NAME)
            ->orderBy('a.createdAt', 'DESC')
            // Zweitsortierung über die (v7, zeitlich sortierbare) ID: mehrere
            // Einträge in derselben Sekunde sonst in zufälliger Reihenfolge.
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults(max(1, min($limit, 500)));

        // Überschneidung [subjectFrom, subjectTo] mit dem angefragten Zeitraum —
        // so zählt "Vorwoche kopiert (05.–11.10.)" auch für die Tagesansicht am 07.10.
        if ($subjectFrom !== null && $subjectTo !== null) {
            $qb->andWhere('a.subjectFrom <= :sTo')
               ->andWhere('a.subjectTo >= :sFrom')
               ->setParameter('sFrom', $subjectFrom, 'date_immutable')
               ->setParameter('sTo', $subjectTo, 'date_immutable');
        }

        return $qb->getQuery()->getResult();
    }

    public function findForReservationsOnDay(Tenant $tenant, Uuid $venueId, \DateTimeImmutable $day, int $limit = 300): array
    {
        $from = $day->setTime(0, 0);
        $to   = $from->modify('+1 day');

        // Bewusster Read-Model-Join über die Modulgrenze (audit_log ↔ reservations):
        // Das Modal braucht Gastname/Uhrzeit/Tisch zu jedem Eintrag, und der Tag
        // ergibt sich nur aus der Reservierung. Einzelabfragen pro Eintrag wären N+1.
        // Treiber ist idx_reservations_venue_starts, der Join läuft über idx_audit_entity.
        // tenant_id auf audit_log zusätzlich zur Venue-Prüfung im Controller.
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT a.id, a.entity_id, a.action, a.employee_number, a.staff_name, a.user_label,
                    a.changes, a.created_at,
                    r.guest_name, r.guest_first_name, r.party_size, r.starts_at,
                    r.table_number, r.table_ids, r.status
               FROM reservations r
               JOIN audit_log a
                 ON a.tenant_id = :tenant
                AND a.entity_type = :type
                AND a.entity_id = r.id
              WHERE r.venue_id = :venue
                AND r.starts_at >= :from
                AND r.starts_at <  :to
              ORDER BY a.created_at DESC, a.id DESC
              LIMIT ' . max(1, min($limit, 1000)),
            [
                'tenant' => $tenant->getId()->toBinary(),
                'type'   => AuditLogEntry::ENTITY_RESERVATION,
                'venue'  => $venueId->toBinary(),
                'from'   => $from->format('Y-m-d H:i:s'),
                'to'     => $to->format('Y-m-d H:i:s'),
            ],
            [
                'tenant' => ParameterType::BINARY,
                'venue'  => ParameterType::BINARY,
            ],
        );

        return array_map(static function (array $row): array {
            $tableIds = $row['table_ids'] !== null ? json_decode((string) $row['table_ids'], true) : null;
            if (!is_array($tableIds) || $tableIds === []) {
                $tableIds = $row['table_number'] !== null ? [(int) $row['table_number']] : [];
            }

            return [
                'id'              => Uuid::fromBinary($row['id'])->toRfc4122(),
                'entity_type'     => AuditLogEntry::ENTITY_RESERVATION,
                'entity_id'       => Uuid::fromBinary($row['entity_id'])->toRfc4122(),
                'action'          => $row['action'],
                'employee_number' => $row['employee_number'] !== null ? (int) $row['employee_number'] : null,
                'staff_name'      => $row['staff_name'],
                'user_label'      => $row['user_label'],
                'changes'         => $row['changes'] !== null ? json_decode((string) $row['changes'], true) : null,
                // DB-Werte sind lokale Wandzeit ohne Zone (wie Doctrine-DATETIME) —
                // als ATOM mit Offset ausgeben wie alle anderen API-Zeitstempel.
                'created_at'      => (new \DateTimeImmutable($row['created_at']))->format(\DateTimeInterface::ATOM),
                'reservation'     => [
                    'guest_name'       => $row['guest_name'],
                    'guest_first_name' => $row['guest_first_name'],
                    'party_size'       => (int) $row['party_size'],
                    'starts_at'        => (new \DateTimeImmutable($row['starts_at']))->format(\DateTimeInterface::ATOM),
                    'table_ids'        => array_map('intval', $tableIds),
                    'status'           => $row['status'],
                ],
            ];
        }, $rows);
    }

    public function findForTenant(
        Tenant $tenant,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        ?int $employeeNumber = null,
        ?string $entityType = null,
        int $limit = 200,
    ): array {
        $qb = $this->createQueryBuilder('a')
            ->where('a.tenant = :tenant')
            ->andWhere('a.createdAt >= :from')
            ->andWhere('a.createdAt < :to')
            ->setParameter('tenant', $tenant->getId(), UuidType::NAME)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('a.createdAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults(max(1, min($limit, 1000)));

        if ($employeeNumber !== null) {
            $qb->andWhere('a.employeeNumber = :emp')->setParameter('emp', $employeeNumber);
        }
        if ($entityType !== null) {
            $qb->andWhere('a.entityType = :type')->setParameter('type', $entityType);
        }

        return $qb->getQuery()->getResult();
    }
}
