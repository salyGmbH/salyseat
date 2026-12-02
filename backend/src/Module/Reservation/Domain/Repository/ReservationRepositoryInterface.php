<?php

declare(strict_types=1);

namespace App\Module\Reservation\Domain\Repository;

use App\Module\Reservation\Domain\Entity\Reservation;
use Symfony\Component\Uid\Uuid;

interface ReservationRepositoryInterface
{
    public function findById(Uuid $id): ?Reservation;

    public function findByToken(string $token): ?Reservation;

    public function findByPaymentIntentId(string $paymentIntentId): ?Reservation;

    /**
     * @return Reservation[]
     */
    public function findByTenant(
        Uuid $tenantId,
        ?string $status = null,
        ?\DateTimeImmutable $date = null,
        int $limit = 50,
        int $offset = 0,
        ?\DateTimeImmutable $dateFrom = null,
        ?\DateTimeImmutable $dateTo = null,
    ): array;

    public function countByTenant(
        Uuid $tenantId,
        ?string $status = null,
        ?\DateTimeImmutable $date = null,
        ?\DateTimeImmutable $dateFrom = null,
        ?\DateTimeImmutable $dateTo = null,
    ): int;

    /**
     * Reservierungen ohne Tischzuweisung, tenant-weit über alle Venues — für
     * das globale Warteliste-Panel im Admin (s. WaitlistController::list).
     * Nur noch "offene" Fälle: Status PENDING (= im Frontend "upcoming"/
     * "Warteliste") und startsAt ab $from, damit bereits erledigte/vergangene
     * Fälle nicht ewig auftauchen.
     *
     * @return Reservation[]
     */
    public function findPendingWithoutTableByTenant(
        Uuid $tenantId,
        \DateTimeImmutable $from,
        int $limit = 100,
    ): array;

    public function save(Reservation $reservation): void;
}
