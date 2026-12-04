<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Command\ReviewTimeClockEntry;

use App\Module\Shift\Application\TimeClockCorrectionGuard;
use App\Module\Shift\Domain\Entity\TimeClockEntry;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Leitung prüft/bearbeitet einen Stempel-Eintrag: bestätigen, Zeiten korrigieren
 * oder als Fehlstempelung löschen — jeder abgeschlossene Eintrag, nicht nur
 * automatisch beendete.
 * Wer das darf, entscheidet der Controller (Berechtigung "zeiterfassung.korrigieren").
 */
final class ReviewTimeClockEntryHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TimeClockCorrectionGuard $guard,
    ) {}

    /** @throws \DomainException */
    public function __invoke(ReviewTimeClockEntryCommand $command): TimeClockEntry
    {
        return $this->guard->withLockedEntry($command->tenantId, $command->entryId, function (TimeClockEntry $entry) use ($command): TimeClockEntry {
            $now = new \DateTimeImmutable();

            if ($command->action === ReviewTimeClockEntryCommand::CONFIRM) {
                $entry->confirmReview($command->by, $now);
            } elseif ($command->action === ReviewTimeClockEntryCommand::CORRECT) {
                if ($command->clockIn === null || $command->clockOut === null) {
                    throw new \DomainException('Bitte Beginn und Ende angeben.');
                }
                $this->guard->assertNoOverlap($entry, $command->clockIn, $command->clockOut);
                $entry->correct($command->clockIn, $command->clockOut, $command->by, $command->reason, $now);
            } elseif ($command->action === ReviewTimeClockEntryCommand::DELETE) {
                $entry->delete($command->by, (string) $command->reason, $now);
            } else {
                throw new \DomainException('Unbekannte Aktion.');
            }

            $this->em->flush();

            return $entry;
        });
    }
}
