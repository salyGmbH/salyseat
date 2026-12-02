<?php

declare(strict_types=1);

namespace App\Module\Shift\Domain\Entity;

use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'time_clock_entries')]
#[ORM\Index(name: 'idx_time_clock_tenant_employee', columns: ['tenant_id', 'employee_id'])]
class TimeClockEntry
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    #[ORM\Column(length: 36)]
    private string $employeeId;

    #[ORM\Column]
    private \DateTimeImmutable $clockInAt;

    /** null = Mitarbeiter ist aktuell noch eingecheckt */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $clockOutAt = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $note = null;

    /**
     * Pausen INNERHALB dieser Schicht — bewusst getrennt von Check-in/Check-out,
     * damit ein Check-out immer eindeutig "Feierabend" bedeutet (relevant für die
     * §5-Ruhezeitprüfung in WorkingTimeComplianceChecker) und eine Pause nicht mehr
     * über einen Zeitlücken-Schwellenwert geraten werden muss.
     * Format: list<array{start: string (ATOM), end: ?string (ATOM)}>. `end === null`
     * bedeutet: Pause läuft gerade noch.
     *
     * @var list<array{start: string, end: ?string}>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $pauses = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(Tenant $tenant, string $employeeId, \DateTimeImmutable $clockInAt)
    {
        $this->id         = Uuid::v7();
        $this->tenant     = $tenant;
        $this->employeeId = $employeeId;
        $this->clockInAt  = $clockInAt;
        $this->createdAt  = new \DateTimeImmutable();
    }

    public function getId(): Uuid { return $this->id; }
    public function getTenant(): Tenant { return $this->tenant; }
    public function getEmployeeId(): string { return $this->employeeId; }
    public function getClockInAt(): \DateTimeImmutable { return $this->clockInAt; }
    public function getClockOutAt(): ?\DateTimeImmutable { return $this->clockOutAt; }
    public function getNote(): ?string { return $this->note; }
    public function isOpen(): bool { return $this->clockOutAt === null; }

    /** @return list<array{start: string, end: ?string}> */
    public function getPauses(): array { return $this->pauses ?? []; }

    public function isOnPause(): bool
    {
        $pauses = $this->getPauses();
        if ($pauses === []) {
            return false;
        }
        return end($pauses)['end'] === null;
    }

    public function startPause(\DateTimeImmutable $at): void
    {
        if (!$this->isOpen()) {
            throw new \DomainException('Bereits ausgecheckt — keine Pause mehr möglich.');
        }
        if ($this->isOnPause()) {
            throw new \DomainException('Bereits in Pause.');
        }

        $pauses   = $this->getPauses();
        $pauses[] = ['start' => $at->format(\DateTimeInterface::ATOM), 'end' => null];
        $this->pauses = $pauses;
    }

    public function endPause(\DateTimeImmutable $at): void
    {
        if (!$this->isOnPause()) {
            throw new \DomainException('Aktuell keine laufende Pause.');
        }

        $pauses = $this->getPauses();
        $lastIndex = array_key_last($pauses);
        $pauses[$lastIndex]['end'] = $at->format(\DateTimeInterface::ATOM);
        $this->pauses = $pauses;
    }

    /** Beginn der aktuell laufenden Pause, falls eine läuft (für die Live-Anzeige). */
    public function currentPauseStartedAt(): ?\DateTimeImmutable
    {
        if (!$this->isOnPause()) {
            return null;
        }
        $pauses = $this->getPauses();
        return new \DateTimeImmutable(end($pauses)['start']);
    }

    /**
     * Summe aller Pausenzeiten in Minuten. Eine noch laufende Pause zählt bis
     * $asOf (Default: jetzt) — relevant für die Live-Anzeige während der Schicht.
     */
    public function pauseMinutes(?\DateTimeImmutable $asOf = null): int
    {
        $asOf  = $asOf ?? new \DateTimeImmutable();
        $total = 0;
        foreach ($this->getPauses() as $p) {
            $start = new \DateTimeImmutable($p['start']);
            $end   = $p['end'] !== null ? new \DateTimeImmutable($p['end']) : $asOf;
            $total += max(0, (int) round(($end->getTimestamp() - $start->getTimestamp()) / 60));
        }
        return $total;
    }

    /**
     * Bezahlte Netto-Arbeitszeit in Minuten (Check-in bis Check-out abzüglich
     * aller dokumentierten Pausen) — Basis für die Lohnabrechnung (DATEV-Export).
     * Bewusst null für noch offene Einträge: eine laufende Schicht hat noch keine
     * abrechenbare Dauer, ein "bis jetzt"-Wert würde im Export still falsche
     * Stunden erzeugen.
     */
    public function netWorkedMinutes(): ?int
    {
        if ($this->clockOutAt === null) {
            return null;
        }

        $gross = (int) round(($this->clockOutAt->getTimestamp() - $this->clockInAt->getTimestamp()) / 60);

        return max(0, $gross - $this->pauseMinutes($this->clockOutAt));
    }

    public function clockOut(\DateTimeImmutable $at, ?string $note = null): void
    {
        if ($this->isOnPause()) {
            throw new \DomainException('Bitte zuerst die Pause beenden, bevor du auschecken kannst.');
        }

        $this->clockOutAt = $at;
        if ($note !== null) {
            $this->note = $note;
        }
    }
}
