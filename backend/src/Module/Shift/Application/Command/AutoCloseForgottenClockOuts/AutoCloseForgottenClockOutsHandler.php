<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Command\AutoCloseForgottenClockOuts;

use App\Module\Shift\Domain\Compliance\PlannedShift;
use App\Module\Shift\Domain\Entity\ShiftSettings;
use App\Module\Shift\Domain\Entity\TimeClockEntry;
use App\Module\Shift\Domain\Repository\ShiftEntryRepositoryInterface;
use App\Module\Shift\Domain\Repository\TimeClockEntryRepositoryInterface;
use App\Module\Shift\Infrastructure\Persistence\TimeClockLock;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Beendet vergessene Stempelungen (läuft alle 15 Min. per Scheduler).
 *
 * Ein Eintrag wird beendet, sobald er die Höchstdauer des Tenants überschritten
 * hat (ShiftSettings::autoCloseAfterMinutes, 0 = aus) UND das geplante
 * Schichtende vorbei ist — eine im Plan bewusst lange Schicht wird also nicht
 * abgeschnitten, solange sie laut Plan noch läuft.
 *
 * Als Ende wird bevorzugt das geplante Schichtende gesetzt (realistischster
 * Wert), sonst Check-in + Höchstdauer. Beides ist eine Annahme, deshalb wird
 * der Eintrag immer als "zu prüfen" markiert (TimeClockEntry::autoClose).
 *
 * Concurrency: derselbe Named Lock wie Ein-/Auschecken (TimeClockLock). Nach
 * dem Sperren wird der Eintrag neu gelesen — hat der Mitarbeiter gerade selbst
 * ausgestempelt, bleibt seine echte Zeit unangetastet.
 */
final class AutoCloseForgottenClockOutsHandler
{
    /** Kleinste einstellbare Höchstdauer — ältere Einträge sind die einzigen Kandidaten. */
    private const MIN_LIMIT_MINUTES = 360;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TimeClockEntryRepositoryInterface $entries,
        private readonly ShiftEntryRepositoryInterface $shifts,
        private readonly TimeClockLock $lock,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return int Anzahl beendeter Einträge */
    public function __invoke(\DateTimeImmutable $now): int
    {
        $limits = []; // tenantId → Minuten (0 = aus)
        $closed = 0;

        foreach ($this->entries->findOpenClockedInBefore($now->modify('-' . self::MIN_LIMIT_MINUTES . ' minutes')) as $candidate) {
            $tenantId   = $candidate->getTenant()->getId()->toRfc4122();
            $employeeId = $candidate->getEmployeeId();

            $limits[$tenantId] ??= $this->em->getRepository(ShiftSettings::class)
                ->findOneBy(['tenant' => $candidate->getTenant()])?->getAutoCloseAfterMinutes() ?? 720;
            $limit = $limits[$tenantId];
            if ($limit === 0) {
                continue;
            }

            if (!$this->lock->acquire($tenantId, $employeeId, 2)) {
                $this->logger->warning('Auto-Ausstempeln übersprungen: Lock belegt', ['tenant' => $tenantId, 'employee' => $employeeId]);
                continue;
            }
            try {
                $this->em->refresh($candidate);
                if (!$candidate->isOpen()) {
                    continue; // inzwischen regulär ausgestempelt
                }

                $plannedEnd = $this->plannedEndFor($candidate);
                $maxEnd     = $candidate->getClockInAt()->modify("+{$limit} minutes");
                $deadline   = $plannedEnd !== null ? max($maxEnd, $plannedEnd) : $maxEnd;
                if ($now < $deadline) {
                    continue;
                }

                $reason = $plannedEnd !== null ? TimeClockEntry::AUTO_CLOSE_PLANNED_END : TimeClockEntry::AUTO_CLOSE_MAX_DURATION;
                $candidate->autoClose($plannedEnd ?? $maxEnd, $reason, $now);
                $this->em->flush();
                ++$closed;

                $this->logger->info('Vergessene Stempelung automatisch beendet', [
                    'tenant'    => $tenantId,
                    'employee'  => $employeeId,
                    'entry'     => $candidate->getId()->toRfc4122(),
                    'clock_in'  => $candidate->getClockInAt()->format(\DateTimeInterface::ATOM),
                    'clock_out' => $candidate->getClockOutAt()?->format(\DateTimeInterface::ATOM),
                    'reason'    => $reason,
                ]);
            } finally {
                $this->lock->release($tenantId, $employeeId);
            }
        }

        return $closed;
    }

    /**
     * Geplantes Ende der Schicht, zu der dieses Einstempeln gehört: Schicht am
     * Check-in-Tag oder (Nachtschicht, nach Mitternacht eingestempelt) am Vortag,
     * deren Zeitraum den Check-in enthält — mit 2 Std. Toleranz für frühes Kommen.
     */
    private function plannedEndFor(TimeClockEntry $entry): ?\DateTimeImmutable
    {
        $clockIn = $entry->getClockInAt();
        $day     = $clockIn->setTime(0, 0);

        foreach ($this->shifts->findByTenantAndDateRange($entry->getTenant()->getId(), $day->modify('-1 day'), $day) as $shiftEntry) {
            if ($shiftEntry->getEmployeeId() !== $entry->getEmployeeId()) continue;
            $planned = PlannedShift::fromEntry($shiftEntry);
            if ($planned === null) continue;
            if ($clockIn >= $planned->start->modify('-2 hours') && $clockIn < $planned->end) {
                return $planned->end;
            }
        }

        return null;
    }
}
