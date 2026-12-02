<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Service;

use App\Module\Shift\Domain\Entity\ShiftSettings;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Entfernt beim Löschen eines Mitarbeiters seine DATEV-Angaben (Personalnummer,
 * eigene Lohnart, Ausschluss) aus den Schichtplan-Einstellungen. Ohne das blieben
 * sie im JSON stehen, bis jemand den DATEV-Dialog erneut speichert.
 *
 * Bewusst OHNE flush(): der Aufrufer löscht den Mitarbeiter und flusht einmal —
 * so landen beide Änderungen in derselben Transaktion (alles oder nichts).
 *
 * Restrisiko: speichert jemand GENAU zeitgleich den DATEV-Dialog mit dem alten
 * Mitarbeiterstand, kann die Personalnummer wieder hineingeschrieben werden. Sie
 * ist dann verwaist (kein Mitarbeiter, keine Stunden → wird nie exportiert) und
 * fällt beim nächsten Speichern des Dialogs heraus. Ein Lock dafür wäre
 * unverhältnismäßig.
 */
final class DatevEmployeeDataEraser
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    public function forget(Tenant $tenant, string $employeeId): void
    {
        $settings = $this->em->getRepository(ShiftSettings::class)->findOneBy(['tenant' => $tenant]);
        if ($settings === null) {
            return;
        }

        $datev = $settings->getDatevExportSettings();
        if (!$datev->hasEmployeeData($employeeId)) {
            return;
        }

        $settings->setDatevExportSettings($datev->withoutEmployee($employeeId));
    }
}
