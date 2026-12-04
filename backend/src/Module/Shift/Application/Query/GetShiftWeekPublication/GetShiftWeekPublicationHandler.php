<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Query\GetShiftWeekPublication;

use App\Module\Shift\Application\ShiftDateRange;
use App\Module\Shift\Domain\Entity\ShiftPlanPublication;
use App\Module\Shift\Domain\Publication\ShiftPlanSnapshot;
use App\Module\Shift\Domain\Repository\ShiftEntryRepositoryInterface;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Status einer Planwoche für die Kopfzeile der Schichtplanung:
 *  - draft:     noch nie veröffentlicht
 *  - published: veröffentlicht, seitdem unverändert
 *  - changed:   veröffentlicht, danach geändert — `changed_employee_ids` sind die
 *               Mitarbeiter, die beim erneuten Veröffentlichen eine Mail bekämen.
 */
final class GetShiftWeekPublicationHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ShiftEntryRepositoryInterface $shifts,
    ) {}

    /**
     * @return array{week_start: string, status: 'draft'|'published'|'changed', published_at: ?string, published_by: ?string, changed_employee_ids: list<string>}
     *
     * @throws \DomainException bei ungültiger Woche
     */
    public function __invoke(GetShiftWeekPublicationQuery $query): array
    {
        $week     = ShiftDateRange::week($query->weekStart);
        $tenantId = Uuid::fromString($query->tenantId);

        $publication = $this->em->getRepository(ShiftPlanPublication::class)->findOneBy([
            'tenant'    => $this->em->getReference(Tenant::class, $tenantId),
            'weekStart' => $week->from,
        ]);

        if ($publication === null) {
            return [
                'week_start'           => $query->weekStart,
                'status'               => 'draft',
                'published_at'         => null,
                'published_by'         => null,
                'changed_employee_ids' => [],
            ];
        }

        $current = ShiftPlanSnapshot::fromShifts($this->shifts->findByTenantAndDateRange($tenantId, $week->from, $week->to));
        $changed = $publication->getSnapshot()->changedEmployeeIds($current);

        return [
            'week_start'           => $query->weekStart,
            'status'               => $changed === [] ? 'published' : 'changed',
            'published_at'         => $publication->getPublishedAt()->format(\DateTimeInterface::ATOM),
            'published_by'         => $publication->getPublishedBy(),
            'changed_employee_ids' => $changed,
        ];
    }
}
