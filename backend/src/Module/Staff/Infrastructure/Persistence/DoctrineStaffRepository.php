<?php

declare(strict_types=1);

namespace App\Module\Staff\Infrastructure\Persistence;

use App\Module\Staff\Domain\Entity\Staff;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

class DoctrineStaffRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Staff::class);
    }

    /** @return Staff[] */
    public function findByTenant(Tenant $tenant): array
    {
        return $this->findBy(['tenant' => $tenant], ['employeeNumber' => 'ASC']);
    }

    /** Ein einzelner Staff-Eintrag über die E-Mail. Spart das Laden des
     *  gesamten Personals, wenn nur ein Name aufgelöst werden soll — etwa beim
     *  Serialisieren einer einzelnen Notiz.
     *
     *  Ohne LOWER() auf der Spalte: die Tabelle liegt in utf8mb4_unicode_ci und
     *  vergleicht damit ohnehin ohne Rücksicht auf Groß-/Kleinschreibung,
     *  während Staff::__construct die Adresse zusätzlich kleingeschrieben
     *  ablegt. Die Funktion brachte also nichts — sie verhinderte nur, dass
     *  MySQL einen Index auf email überhaupt in Betracht ziehen kann. Der
     *  Parameter wird weiterhin normalisiert, damit der Aufrufer sich um die
     *  Schreibweise nicht kümmern muss. */
    public function findByTenantAndEmail(Tenant $tenant, string $email): ?Staff
    {
        return $this->createQueryBuilder('s')
            ->where('s.tenant = :tenant')
            ->andWhere('s.email = :email')
            // UUID mit explizitem Typ, nicht die Entity: in DQL bindet Doctrine
            // ein übergebenes Tenant-Objekt sonst als Text gegen die
            // BINARY(16)-Spalte und findet still nichts.
            ->setParameter('tenant', $tenant->getId(), UuidType::NAME)
            ->setParameter('email', mb_strtolower(trim($email)))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findById(Uuid $id): ?Staff
    {
        return $this->findOneBy(['id' => $id]);
    }

    public function findActiveByTenantAndNumber(Tenant $tenant, int $employeeNumber): ?Staff
    {
        return $this->findOneBy([
            'tenant'         => $tenant,
            'employeeNumber' => $employeeNumber,
            'active'         => true,
        ]);
    }

    public function nextEmployeeNumber(Tenant $tenant): int
    {
        $max = $this->createQueryBuilder('s')
            ->select('MAX(s.employeeNumber)')
            ->where('IDENTITY(s.tenant) = :tenantId')
            ->setParameter('tenantId', $tenant->getId()->toBinary())
            ->getQuery()
            ->getSingleScalarResult();

        return ($max === null ? 0 : (int) $max) + 1;
    }
}
