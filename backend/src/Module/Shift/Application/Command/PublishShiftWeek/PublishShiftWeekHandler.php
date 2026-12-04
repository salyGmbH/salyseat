<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Command\PublishShiftWeek;

use App\Messenger\Message\SendShiftPlanPublished;
use App\Module\Shift\Application\Audit\ShiftAuditFormatter;
use App\Module\Shift\Application\ShiftDateRange;
use App\Module\Shift\Domain\Entity\ShiftEntry;
use App\Module\Shift\Domain\Entity\ShiftPlanPublication;
use App\Module\Shift\Domain\Entity\ShiftSettings;
use App\Module\Shift\Domain\Publication\ShiftPlanSnapshot;
use App\Module\Shift\Domain\Repository\ShiftEntryRepositoryInterface;
use App\Module\Staff\Domain\Entity\Staff;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Veröffentlicht eine Planwoche (Entwurf → veröffentlicht) und benachrichtigt
 * die betroffenen Mitarbeiter:
 *  - erste Veröffentlichung: alle mit mindestens einem Eintrag in der Woche,
 *  - erneute Veröffentlichung: nur, wessen Einträge sich seit der letzten
 *    Veröffentlichung unterscheiden (auch wer ganz ausgeplant wurde).
 *
 * Concurrency: Lesen des alten Stands, Vergleich und Speichern laufen in einer
 * Transaktion mit Zeilensperre — ein zweiter, gleichzeitiger Klick wartet und
 * sieht danach keinen Unterschied mehr, statt dieselben Mails noch einmal zu
 * verschicken. Zwei gleichzeitige ERST-Veröffentlichungen (noch keine Zeile zum
 * Sperren) fängt der Unique-Index ab. Die Mails gehen erst NACH dem Commit raus:
 * scheitert das Speichern, hat niemand eine Mail über einen Stand bekommen,
 * der nie gespeichert wurde.
 */
final class PublishShiftWeekHandler
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ShiftEntryRepositoryInterface $shifts,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {}

    /** @throws \DomainException bei ungültiger Woche oder paralleler Erst-Veröffentlichung */
    public function __invoke(PublishShiftWeekCommand $command): PublishShiftWeekResult
    {
        $week     = ShiftDateRange::week($command->weekStart);
        $tenantId = Uuid::fromString($command->tenantId);
        $tenant   = $this->em->getReference(Tenant::class, $tenantId);

        try {
            /** @var array{first: bool, recipients: list<string>, entries: list<ShiftEntry>} $outcome */
            $outcome = $this->em->wrapInTransaction(function () use ($tenant, $tenantId, $week, $command): array {
                $publication = $this->em->createQueryBuilder()
                    ->select('p')->from(ShiftPlanPublication::class, 'p')
                    ->where('p.tenant = :tenant')
                    ->andWhere('p.weekStart = :week')
                    // UUID mit explizitem Typ binden (BINARY(16)) — als Entity/Text
                    // gebunden findet die Abfrage die Zeile still nicht, und die
                    // zweite Veröffentlichung liefe in den Unique-Index.
                    ->setParameter('tenant', $tenantId, UuidType::NAME)
                    ->setParameter('week', $week->from, Types::DATE_IMMUTABLE)
                    ->getQuery()
                    ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                    ->getOneOrNullResult();

                $entries  = $this->shifts->findByTenantAndDateRange($tenantId, $week->from, $week->to);
                $snapshot = ShiftPlanSnapshot::fromShifts($entries);
                $now      = new \DateTimeImmutable();

                if ($publication === null) {
                    $this->em->persist(new ShiftPlanPublication($tenant, $week->from, $snapshot, $now, $command->publishedBy));
                    $this->em->flush();

                    return ['first' => true, 'recipients' => $snapshot->employeeIds(), 'entries' => $entries];
                }

                $changed = $publication->getSnapshot()->changedEmployeeIds($snapshot);
                if ($changed !== []) {
                    $publication->republish($snapshot, $now, $command->publishedBy);
                    $this->em->flush();
                }

                return ['first' => false, 'recipients' => $changed, 'entries' => $entries];
            });
        } catch (UniqueConstraintViolationException) {
            throw new \DomainException('Diese Woche wurde gerade an einem anderen Gerät veröffentlicht. Bitte die Seite neu laden.');
        }

        if (!$outcome['first'] && $outcome['recipients'] === []) {
            return new PublishShiftWeekResult($week->weekLabel(), false, true, [], []);
        }

        [$notified, $skipped] = $command->notify
            ? $this->notify($tenantId, $week, $outcome['recipients'], $outcome['entries'], !$outcome['first'])
            : [[], []];

        $this->logger->info('Schichtplan veröffentlicht', [
            'tenant'   => $command->tenantId,
            'week'     => $command->weekStart,
            'first'    => $outcome['first'],
            'notified' => count($notified),
            'skipped'  => count($skipped),
        ]);

        return new PublishShiftWeekResult($week->weekLabel(), $outcome['first'], false, $notified, $skipped);
    }

    /**
     * @param list<string>     $recipientIds
     * @param list<ShiftEntry> $entries
     *
     * @return array{0: list<string>, 1: list<string>} [benachrichtigt, übersprungen]
     */
    private function notify(Uuid $tenantId, ShiftDateRange $week, array $recipientIds, array $entries, bool $isUpdate): array
    {
        $tenant = $this->em->getRepository(Tenant::class)->find($tenantId);
        $staff  = [];
        $names  = [];
        foreach ($this->em->getRepository(Staff::class)->findBy(['tenant' => $tenant]) as $s) {
            $staff[$s->getId()->toRfc4122()] = $s;
            $names[$s->getId()->toRfc4122()] = $s->getName();
        }

        $settings  = $this->em->getRepository(ShiftSettings::class)->findOneBy(['tenant' => $tenant]);
        $formatter = new ShiftAuditFormatter($names, $settings?->getUserShifts());

        $lines = [];
        foreach ($entries as $entry) {
            $lines[$entry->getEmployeeId()][] = $formatter->describeDay($entry);
        }

        $notified = [];
        $skipped  = [];
        foreach ($recipientIds as $employeeId) {
            $member = $staff[$employeeId] ?? null;
            if ($member === null) {
                continue; // inzwischen gelöschter Mitarbeiter
            }
            $email = $member->getEmail();
            if (!$member->isActive() || $email === null || $email === '') {
                $skipped[] = $member->getName();
                continue;
            }

            $this->bus->dispatch(new SendShiftPlanPublished(
                tenantId:       $tenantId->toRfc4122(),
                recipientEmail: $email,
                recipientName:  $member->getName(),
                venueName:      $tenant?->getName() ?? '',
                weekLabel:      $week->weekLabel(),
                lines:          $lines[$employeeId] ?? [],
                isUpdate:       $isUpdate,
            ));
            $notified[] = $member->getName();
        }

        return [$notified, $skipped];
    }
}
