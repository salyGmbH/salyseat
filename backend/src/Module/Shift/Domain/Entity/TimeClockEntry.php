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
// Hintergrund-Job (vergessenes Ausstempeln) sucht tenantübergreifend nach offenen Einträgen.
#[ORM\Index(name: 'idx_time_clock_open', columns: ['clock_out_at', 'clock_in_at'])]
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

    // ── Vergessenes Ausstempeln ──────────────────────────────────────────────
    // Bleibt ein Eintrag über die Höchstdauer offen, beendet ihn das System
    // (app:time-clock:auto-close) — aber nie stillschweigend: der Eintrag ist
    // danach "zu prüfen", bis die Leitung ihn bestätigt oder korrigiert. Jede
    // Änderung an den Zeiten landet im Verlauf ($corrections); die ursprünglich
    // gestempelte bzw. automatisch gesetzte Zeit geht dadurch nie verloren.

    public const REVIEW_PENDING   = 'pending';
    public const REVIEW_CONFIRMED = 'confirmed';

    /** Ende auf das geplante Schichtende gesetzt bzw. nach der Höchstdauer. */
    public const AUTO_CLOSE_PLANNED_END = 'planned_end';
    public const AUTO_CLOSE_MAX_DURATION = 'max_duration';

    /** Längster Eintrag, den eine Korrektur/Angabe setzen darf — fängt Tippfehler (falscher Tag) ab. */
    private const MAX_CORRECTED_MINUTES = 24 * 60;

    /** Zeitpunkt, an dem das System den Eintrag beendet hat (null = normal ausgestempelt). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $autoClosedAt = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $autoCloseReason = null;

    /** null = nichts zu prüfen, 'pending' = automatisch beendet/ungeprüft, 'confirmed' = geprüft */
    #[ORM\Column(length: 20, nullable: true)]
    private ?string $reviewStatus = null;

    /** Was der Mitarbeiter beim nächsten Einstempeln als tatsächliches Ende angegeben hat. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $selfReportedClockOutAt = null;

    /**
     * Verlauf aller Änderungen nach dem Stempeln.
     * @var list<array{at: string, by: string, kind: string, clock_in: array{from: string, to: string}|null, clock_out: array{from: ?string, to: string}|null, reason: ?string}>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $corrections = null;

    /**
     * Fehlstempelung entfernt (weiches Löschen): zählt nirgends mehr (Auswertung,
     * DATEV, Soll/Ist, ArbZG), bleibt aber als Nachweis erhalten — wer/wann/warum
     * steht im Verlauf ($corrections, kind 'delete').
     */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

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

    public function getAutoClosedAt(): ?\DateTimeImmutable { return $this->autoClosedAt; }
    public function getAutoCloseReason(): ?string { return $this->autoCloseReason; }
    public function getReviewStatus(): ?string { return $this->reviewStatus; }
    public function needsReview(): bool { return $this->reviewStatus === self::REVIEW_PENDING; }
    public function isDeleted(): bool { return $this->deletedAt !== null; }
    public function getDeletedAt(): ?\DateTimeImmutable { return $this->deletedAt; }
    public function getSelfReportedClockOutAt(): ?\DateTimeImmutable { return $this->selfReportedClockOutAt; }

    /** @return list<array{at: string, by: string, kind: string, clock_in: array{from: string, to: string}|null, clock_out: array{from: ?string, to: string}|null, reason: ?string}> */
    public function getCorrections(): array { return $this->corrections ?? []; }

    /**
     * Vergessenes Ausstempeln: Eintrag zum Zeitpunkt $end beenden und zur
     * Prüfung markieren. $end wird auf [Check-in, $now] begrenzt; eine noch
     * laufende Pause endet mit — Pausen nach $end entfallen.
     */
    public function autoClose(\DateTimeImmutable $end, string $reason, \DateTimeImmutable $now): void
    {
        if (!$this->isOpen()) {
            throw new \DomainException('Der Eintrag ist bereits beendet.');
        }
        if (!in_array($reason, [self::AUTO_CLOSE_PLANNED_END, self::AUTO_CLOSE_MAX_DURATION], true)) {
            throw new \DomainException('Unbekannter Grund für das automatische Beenden.');
        }

        $end = min(max($end, $this->clockInAt), $now);
        $this->clampPausesTo($this->clockInAt, $end);
        $this->clockOutAt      = $end;
        $this->autoClosedAt    = $now;
        $this->autoCloseReason = $reason;
        $this->reviewStatus    = self::REVIEW_PENDING;
    }

    /**
     * Angabe des Mitarbeiters beim nächsten Einstempeln ("Wann bist du gegangen?").
     * Übernimmt die Zeit (genauer als die automatische), bleibt aber zu prüfen —
     * bestätigen muss weiterhin die Leitung. Nur einmal möglich.
     */
    public function reportClockOut(\DateTimeImmutable $clockOut, string $by, \DateTimeImmutable $now): void
    {
        $this->assertNotDeleted();
        if (!$this->needsReview() || $this->autoClosedAt === null) {
            throw new \DomainException('Für diesen Eintrag ist keine Angabe nötig.');
        }
        if ($this->selfReportedClockOutAt !== null) {
            throw new \DomainException('Für diesen Eintrag wurde bereits eine Zeit angegeben.');
        }
        $this->assertValidRange($this->clockInAt, $clockOut, $now);

        $this->recordChange('self_report', $by, null, $clockOut, null, $now);
        $this->selfReportedClockOutAt = $clockOut;
        $this->clampPausesTo($this->clockInAt, $clockOut);
        $this->clockOutAt = $clockOut;
    }

    /** Leitung: Zeiten korrigieren. Ein zu prüfender Eintrag gilt damit als geprüft. */
    public function correct(\DateTimeImmutable $clockIn, \DateTimeImmutable $clockOut, string $by, ?string $reason, \DateTimeImmutable $now): void
    {
        $this->assertNotDeleted();
        if ($this->isOpen()) {
            throw new \DomainException('Bitte den Eintrag zuerst beenden (auschecken), dann korrigieren.');
        }
        // Eingaben kommen minutengenau — gleiche Minute heißt "nicht geändert",
        // sonst würden gestempelte Sekunden still abgeschnitten (und als Änderung protokolliert).
        $clockIn  = self::sameMinute($clockIn, $this->clockInAt) ? $this->clockInAt : $clockIn;
        $clockOut = self::sameMinute($clockOut, $this->clockOutAt) ? $this->clockOutAt : $clockOut;
        if ($clockIn == $this->clockInAt && $clockOut == $this->clockOutAt) {
            throw new \DomainException('Die Zeiten sind unverändert — zum Übernehmen bitte „Zeit stimmt“ wählen.');
        }
        $this->assertValidRange($clockIn, $clockOut, $now);

        $this->recordChange('correction', $by, $clockIn, $clockOut, $reason, $now);
        $this->clampPausesTo($clockIn, $clockOut);
        $this->clockInAt  = $clockIn;
        $this->clockOutAt = $clockOut;
        if ($this->reviewStatus !== null) {
            $this->reviewStatus = self::REVIEW_CONFIRMED;
        }
    }

    /** Leitung: Fehlstempelung entfernen — nur abgeschlossene Einträge, Grund ist Pflicht. */
    public function delete(string $by, string $reason, \DateTimeImmutable $now): void
    {
        $this->assertNotDeleted();
        if ($this->isOpen()) {
            throw new \DomainException('Bitte den Eintrag zuerst beenden (auschecken), dann löschen.');
        }
        if (trim($reason) === '') {
            throw new \DomainException('Bitte einen Grund für das Löschen angeben.');
        }
        $this->recordChange('delete', $by, null, null, $reason, $now);
        $this->deletedAt    = $now;
        $this->reviewStatus = null; // gelöscht muss nicht mehr geprüft werden
    }

    /** Leitung: automatisch gesetzte (bzw. vom Mitarbeiter angegebene) Zeit ist richtig. */
    public function confirmReview(string $by, \DateTimeImmutable $now): void
    {
        $this->assertNotDeleted();
        if (!$this->needsReview()) {
            throw new \DomainException('Dieser Eintrag muss nicht geprüft werden.');
        }
        $this->recordChange('confirm', $by, null, null, null, $now);
        $this->reviewStatus = self::REVIEW_CONFIRMED;
    }

    private function assertNotDeleted(): void
    {
        if ($this->deletedAt !== null) {
            throw new \DomainException('Dieser Eintrag wurde gelöscht.');
        }
    }

    private static function sameMinute(\DateTimeImmutable $a, ?\DateTimeImmutable $b): bool
    {
        return $b !== null && $a->format('Y-m-d H:i') === $b->format('Y-m-d H:i');
    }

    private function assertValidRange(\DateTimeImmutable $clockIn, \DateTimeImmutable $clockOut, \DateTimeImmutable $now): void
    {
        if ($clockOut <= $clockIn) {
            throw new \DomainException('Das Ende muss nach dem Beginn liegen.');
        }
        if ($clockOut > $now) {
            throw new \DomainException('Das Ende darf nicht in der Zukunft liegen.');
        }
        if ($clockOut->getTimestamp() - $clockIn->getTimestamp() > self::MAX_CORRECTED_MINUTES * 60) {
            throw new \DomainException('Ein Eintrag darf höchstens 24 Stunden dauern. Bitte das Datum prüfen.');
        }
    }

    private function recordChange(string $kind, string $by, ?\DateTimeImmutable $clockIn, ?\DateTimeImmutable $clockOut, ?string $reason, \DateTimeImmutable $now): void
    {
        $fmt = static fn (?\DateTimeImmutable $d): ?string => $d?->format(\DateTimeInterface::ATOM);
        $changedIn = $clockIn !== null && $clockIn != $this->clockInAt;

        $list   = $this->getCorrections();
        $list[] = [
            'at'        => $fmt($now),
            'by'        => $by,
            'kind'      => $kind,
            'clock_in'  => $changedIn ? ['from' => $fmt($this->clockInAt), 'to' => $fmt($clockIn)] : null,
            'clock_out' => $clockOut !== null && $clockOut != $this->clockOutAt ? ['from' => $fmt($this->clockOutAt), 'to' => $fmt($clockOut)] : null,
            'reason'    => $reason !== null && trim($reason) !== '' ? trim($reason) : null,
        ];
        $this->corrections = $list;
    }

    /** Pausen auf [von, bis] begrenzen; laufende Pausen enden spätestens bei "bis". */
    private function clampPausesTo(\DateTimeImmutable $from, \DateTimeImmutable $to): void
    {
        $result = [];
        foreach ($this->getPauses() as $p) {
            $start = max(new \DateTimeImmutable($p['start']), $from);
            $end   = min($p['end'] !== null ? new \DateTimeImmutable($p['end']) : $to, $to);
            if ($end > $start) {
                $result[] = ['start' => $start->format(\DateTimeInterface::ATOM), 'end' => $end->format(\DateTimeInterface::ATOM)];
            }
        }
        $this->pauses = $result === [] ? null : $result;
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
