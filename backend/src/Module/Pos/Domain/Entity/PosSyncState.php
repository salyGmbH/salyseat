<?php

declare(strict_types=1);

namespace App\Module\Pos\Domain\Entity;

use App\Module\Pos\Infrastructure\Persistence\DoctrinePosSyncStateRepository;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Sync-Zustand der Kassenschnittstelle pro Tenant — und der Schutz davor, das
 * Kassensystem zu überlasten (mtMax schaltet die API bei Missbrauch ab):
 *
 *  - nextSyncAt:   frühester nächster Abruf. Normal alle INTERVAL Sekunden
 *                  (Anbieter empfiehlt 1 Minute, Minimum 30 Sekunden).
 *  - Backoff:      jeder Fehler in Folge verdoppelt die Wartezeit bis MAX_BACKOFF —
 *                  ein dauerhaft gestörter Server wird höchstens alle 6 h gefragt.
 *  - pausedReason: Zugangsdaten abgelehnt → kein automatischer Abruf mehr, bis
 *                  jemand die Daten neu speichert oder erfolgreich testet.
 *  - lockedUntil:  verhindert parallele Läufe für denselben Tenant (atomarer
 *                  Claim per UPDATE, s. Repository) — läuft nach LOCK_TTL ab, falls
 *                  ein Prozess abstürzt.
 */
#[ORM\Entity(repositoryClass: DoctrinePosSyncStateRepository::class)]
#[ORM\Table(name: 'pos_sync_states')]
#[ORM\UniqueConstraint(name: 'uq_pos_sync_state_tenant', columns: ['tenant_id'])]
class PosSyncState
{
    public const INTERVAL_SECONDS     = 120;
    public const MAX_BACKOFF_SECONDS  = 6 * 3600;
    public const LOCK_TTL_SECONDS     = 300;
    public const PAUSED_AUTH          = 'auth';

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne(targetEntity: Tenant::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Tenant $tenant;

    /** Delta-Merkmale je Kassentabelle, unverändert wie vom Server geliefert. */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $cursors = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $nextSyncAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lockedUntil = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $consecutiveFailures = 0;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastAttemptAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastSuccessAt = null;

    #[ORM\Column(length: 500, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $pausedReason = null;

    public function __construct(Tenant $tenant)
    {
        $this->id     = Uuid::v7();
        $this->tenant = $tenant;
    }

    public function getId(): Uuid { return $this->id; }
    public function getTenant(): Tenant { return $this->tenant; }
    public function getNextSyncAt(): ?\DateTimeImmutable { return $this->nextSyncAt; }
    public function getConsecutiveFailures(): int { return $this->consecutiveFailures; }
    public function getLastAttemptAt(): ?\DateTimeImmutable { return $this->lastAttemptAt; }
    public function getLastSuccessAt(): ?\DateTimeImmutable { return $this->lastSuccessAt; }
    public function getLastError(): ?string { return $this->lastError; }
    public function getPausedReason(): ?string { return $this->pausedReason; }

    public function cursor(string $table): ?string
    {
        $c = $this->cursors[$table] ?? null;

        return is_string($c) && $c !== '' ? $c : null;
    }

    /** Nach jeder verarbeiteten Seite — ein Absturz danach wiederholt nur die laufende Seite. */
    public function advanceCursor(string $table, string $cursor): void
    {
        $this->cursors         = $this->cursors ?? [];
        $this->cursors[$table] = $cursor;
    }

    public function isDue(\DateTimeImmutable $now): bool
    {
        return $this->pausedReason === null
            && ($this->nextSyncAt === null || $this->nextSyncAt <= $now);
    }

    /** @param bool $morePending Seitenlimit erreicht, Server hat noch Daten → bald weiter */
    public function recordSuccess(\DateTimeImmutable $now, bool $morePending = false): void
    {
        $this->lastAttemptAt       = $now;
        $this->lastSuccessAt       = $now;
        $this->consecutiveFailures = 0;
        $this->lastError           = null;
        $this->nextSyncAt          = $now->modify('+' . ($morePending ? 60 : self::INTERVAL_SECONDS) . ' seconds');
    }

    public function recordFailure(\DateTimeImmutable $now, string $error, ?int $retryAfterSeconds = null): void
    {
        $this->lastAttemptAt = $now;
        $this->consecutiveFailures++;
        $this->lastError  = mb_substr($error, 0, 500);
        $delay            = max(self::backoffSeconds($this->consecutiveFailures), min($retryAfterSeconds ?? 0, self::MAX_BACKOFF_SECONDS));
        $this->nextSyncAt = $now->modify("+{$delay} seconds");
    }

    public function pauseForAuth(\DateTimeImmutable $now, string $error): void
    {
        $this->lastAttemptAt = $now;
        $this->pausedReason  = self::PAUSED_AUTH;
        $this->lastError     = mb_substr($error, 0, 500);
        $this->nextSyncAt    = null;
    }

    /**
     * Zugangsdaten neu gespeichert bzw. Test erfolgreich: Pause und Backoff
     * aufheben, nächster Lauf sofort. $resetCursors bei Kontowechsel — die
     * Delta-Merkmale gehören zum alten Konto.
     */
    public function reset(bool $resetCursors): void
    {
        $this->pausedReason        = null;
        $this->consecutiveFailures = 0;
        $this->lastError           = null;
        $this->nextSyncAt          = null;
        if ($resetCursors) {
            $this->cursors       = null;
            $this->lastSuccessAt = null;
        }
    }

    /** 2, 4, 8, … Minuten, gedeckelt auf 6 Stunden. */
    public static function backoffSeconds(int $failures): int
    {
        if ($failures <= 0) {
            return self::INTERVAL_SECONDS;
        }
        $exp = min($failures, 20); // 2^20 * 120 s liegt weit über dem Deckel — kein Überlauf

        return (int) min(self::INTERVAL_SECONDS * (2 ** ($exp - 1)), self::MAX_BACKOFF_SECONDS);
    }
}
