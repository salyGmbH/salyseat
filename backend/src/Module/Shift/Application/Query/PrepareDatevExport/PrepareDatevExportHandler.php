<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Query\PrepareDatevExport;

use App\Module\Shift\Domain\Datev\DatevExportSettings;
use App\Module\Shift\Domain\Datev\PayrollAggregator;
use App\Module\Shift\Domain\Datev\PayrollExport;
use App\Module\Shift\Domain\Datev\PayrollPeriod;
use App\Module\Shift\Domain\Entity\ShiftSettings;
use App\Module\Shift\Domain\Repository\TimeClockEntryRepositoryInterface;
use App\Module\Staff\Domain\Entity\Staff;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Bereitet den DATEV-Monatsexport der Zeiterfassung auf — dieselbe Berechnung
 * für Vorschau und Download, damit der Admin exakt das herunterlädt, was er
 * vorher gesehen hat. Rein lesend, keine Sperren nötig: Stempelvorgänge, die
 * parallel laufen, landen entweder vollständig in der Datei oder gar nicht
 * (offene Einträge blockieren den Export ohnehin).
 */
final class PrepareDatevExportHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TimeClockEntryRepositoryInterface $entries,
        private readonly PayrollAggregator $aggregator,
    ) {}

    /**
     * @return array{export: PayrollExport, settings: DatevExportSettings}
     *
     * @throws \DomainException bei ungültigem Monat
     */
    public function __invoke(PrepareDatevExportQuery $query): array
    {
        $tenantId = Uuid::fromString($query->tenantId);
        $period   = PayrollPeriod::fromString($query->month);
        // Referenz statt roher UUID in findBy() — gleiches Muster wie im
        // ShiftPlanController, damit Doctrine den Tenant korrekt als BINARY(16) bindet.
        $tenant   = $this->em->getReference(Tenant::class, $tenantId);

        $settingsEntity = $this->em->getRepository(ShiftSettings::class)->findOneBy(['tenant' => $tenant]);
        $settings       = $settingsEntity?->getDatevExportSettings() ?? DatevExportSettings::fromArray(null);

        // Alle Mitarbeiter inkl. inaktiver: wer im Monat gearbeitet hat und danach
        // deaktiviert wurde, muss trotzdem abgerechnet werden.
        $names = [];
        foreach ($this->em->getRepository(Staff::class)->findBy(['tenant' => $tenant]) as $staff) {
            $names[$staff->getId()->toRfc4122()] = $staff->getName();
        }

        $export = $this->aggregator->aggregate(
            $period,
            $settings,
            $this->entries->findByTenantAndClockInRange($tenantId, $period->start(), $period->endExclusive()),
            $names,
            new \DateTimeImmutable(),
        );

        return ['export' => $export, 'settings' => $settings];
    }
}
