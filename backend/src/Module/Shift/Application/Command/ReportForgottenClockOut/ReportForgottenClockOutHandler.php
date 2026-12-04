<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Command\ReportForgottenClockOut;

use App\Module\Shift\Application\TimeClockCorrectionGuard;
use App\Module\Shift\Domain\Entity\TimeClockEntry;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Beim nächsten Einstempeln: Mitarbeiter gibt an, wann er beim automatisch
 * beendeten Eintrag tatsächlich gegangen ist. Bleibt "zu prüfen" für die Leitung.
 */
final class ReportForgottenClockOutHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TimeClockCorrectionGuard $guard,
    ) {}

    /** @throws \DomainException */
    public function __invoke(ReportForgottenClockOutCommand $command): TimeClockEntry
    {
        return $this->guard->withLockedEntry($command->tenantId, $command->entryId, function (TimeClockEntry $entry) use ($command): TimeClockEntry {
            // Fremde Einträge nicht über diesen (Kiosk-)Weg ändern lassen.
            if ($entry->getEmployeeId() !== $command->employeeId) {
                throw new \DomainException('Dieser Eintrag gehört zu einem anderen Mitarbeiter.');
            }
            $this->guard->assertNoOverlap($entry, $entry->getClockInAt(), $command->clockOut);
            $entry->reportClockOut($command->clockOut, $command->employeeName, new \DateTimeImmutable());
            $this->em->flush();

            return $entry;
        });
    }
}
