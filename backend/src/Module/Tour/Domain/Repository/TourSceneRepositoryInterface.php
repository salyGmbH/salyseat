<?php

declare(strict_types=1);

namespace App\Module\Tour\Domain\Repository;

use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Tour\Domain\Entity\TourScene;
use App\Module\Venue\Domain\Entity\Venue;
use Symfony\Component\Uid\Uuid;

interface TourSceneRepositoryInterface
{
    public function save(TourScene $scene): void;

    public function delete(TourScene $scene): void;

    /** Nur innerhalb des Mandanten — fremde IDs liefern null. */
    public function findForTenant(Uuid $id, Tenant $tenant): ?TourScene;

    /** @return list<TourScene> sortiert nach position */
    public function findByVenue(Venue $venue): array;

    /** @return list<TourScene> alle Standpunkte aktiver Venues des Mandanten (Widget), sortiert */
    public function findPublicByTenant(Tenant $tenant): array;

    public function countByVenue(Venue $venue): int;

    public function existsForTenant(Tenant $tenant): bool;
}
