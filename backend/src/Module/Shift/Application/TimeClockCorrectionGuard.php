<?php

declare(strict_types=1);

namespace App\Module\Shift\Application;

use App\Module\Shift\Domain\Entity\TimeClockEntry;
use App\Module\Shift\Domain\Repository\TimeClockEntryRepositoryInterface;
use App\Module\Shift\Infrastructure\Persistence\TimeClockLock;
use Symfony\Component\Uid\Uuid;

/**
 * Gemeinsamer Rahmen für nachträgliche Änderungen an Stempelzeiten:
 * Eintrag tenant-sicher laden, unter dem Mitarbeiter-Lock (wie Ein-/Auschecken)
 * ändern und Überschneidungen mit anderen Einträgen verhindern.
 */
final class TimeClockCorrectionGuard
{
    public function __construct(
        private readonly TimeClockEntryRepositoryInterface $entries,
        private readonly TimeClockLock $lock,
    ) {}

    /**
     * @template T
     * @param callable(TimeClockEntry): T $change
     * @return T
     * @throws \DomainException
     */
    public function withLockedEntry(string $tenantId, string $entryId, callable $change): mixed
    {
        if (!Uuid::isValid($entryId)) {
            throw new TimeClockEntryNotFound();
        }
        $entry = $this->entries->findOneForTenant(Uuid::fromString($tenantId), Uuid::fromString($entryId));
        if ($entry === null) {
            throw new TimeClockEntryNotFound();
        }

        $employeeId = $entry->getEmployeeId();
        if (!$this->lock->acquire($tenantId, $employeeId)) {
            throw new \DomainException('Die Zeiterfassung ist gerade stark ausgelastet. Bitte versuche es in einem Moment erneut.');
        }
        try {
            return $change($entry);
        } finally {
            $this->lock->release($tenantId, $employeeId);
        }
    }

    /** @throws \DomainException */
    public function assertNoOverlap(TimeClockEntry $entry, \DateTimeImmutable $from, \DateTimeImmutable $to): void
    {
        $others = $this->entries->findOverlapping($entry->getTenant()->getId(), $entry->getEmployeeId(), $from, $to, $entry->getId());
        if ($others !== []) {
            $o = $others[0];
            throw new \DomainException(sprintf(
                'Überschneidet sich mit einem anderen Eintrag (%s – %s).',
                $o->getClockInAt()->format('d.m. H:i'),
                $o->getClockOutAt()?->format('H:i') ?? 'läuft',
            ));
        }
    }
}
