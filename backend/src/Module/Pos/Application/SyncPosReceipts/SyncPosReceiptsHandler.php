<?php

declare(strict_types=1);

namespace App\Module\Pos\Application\SyncPosReceipts;

use App\Module\Pos\Application\PosClientFactory;
use App\Module\Pos\Domain\Entity\PosSyncState;
use App\Module\Pos\Domain\Exception\PosAuthException;
use App\Module\Pos\Domain\Exception\PosException;
use App\Module\Pos\Domain\Exception\PosProtocolException;
use App\Module\Pos\Domain\Exception\PosTransientException;
use App\Module\Pos\Infrastructure\Persistence\DoctrinePosReceiptRepository;
use App\Module\Pos\Infrastructure\Persistence\DoctrinePosSyncStateRepository;
use App\Module\Tenant\Domain\Entity\Tenant;
use Psr\Log\LoggerInterface;

/**
 * Ein Sync-Lauf für einen Tenant: Belege seit dem letzten Delta-Merkmal lesen
 * und lokal übernehmen. Nur lesend gegenüber der Kasse.
 *
 * Schutz vor Endlosschleifen / Überlast beim Anbieter:
 *  - höchstens MAX_PAGES Abrufe pro Lauf, Rest im nächsten Lauf (60 s später)
 *  - Abbruch, wenn das Delta-Merkmal sich trotz voller Seite nicht bewegt
 *  - nie zwei Läufe gleichzeitig pro Tenant (Claim in der DB)
 *  - Fehler → Backoff bzw. Pause (PosSyncState), keine sofortige Wiederholung
 *  - wirft nie: ein Tenant darf den Lauf der übrigen nicht abbrechen
 */
class SyncPosReceiptsHandler
{
    public const TABLE      = 'sd_receipts';
    public const PAGE_SIZE  = 500;
    public const MAX_PAGES  = 5;
    /** Erstabruf: wie weit zurück (sonst käme die komplette Kassenhistorie). */
    public const INITIAL_DAYS = 35;

    public function __construct(
        private readonly PosClientFactory $clients,
        private readonly DoctrinePosSyncStateRepository $states,
        private readonly DoctrinePosReceiptRepository $receipts,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(Tenant $tenant, \DateTimeImmutable $now): SyncPosReceiptsResult
    {
        $client = $this->clients->forTenant($tenant);
        if ($client === null) {
            return SyncPosReceiptsResult::skipped('nicht eingerichtet');
        }

        $state = $this->states->getOrCreate($tenant);
        if (!$state->isDue($now)) {
            return SyncPosReceiptsResult::skipped($state->getPausedReason() !== null ? 'pausiert' : 'nicht fällig');
        }
        if (!$this->states->claim($state, $now)) {
            return SyncPosReceiptsResult::skipped('läuft bereits');
        }

        $tenantId = (string) $tenant->getId();
        $pages    = 0;
        $written  = 0;
        $skipped  = 0;
        $more     = false;

        try {
            $cursor = $state->cursor(self::TABLE);
            $since  = $cursor === null ? $now->modify('-' . self::INITIAL_DAYS . ' days')->setTime(0, 0) : null;

            while ($pages < self::MAX_PAGES) {
                $result = $client->readReceipts($cursor, $since, self::PAGE_SIZE);
                $pages++;

                $written += $this->receipts->upsert($tenantId, $result->rows);
                $skipped += $result->skipped;

                // Merkmal nach jeder Seite sichern — ein Abbruch wiederholt nur die laufende Seite.
                $previous = $cursor;
                $cursor   = $result->cursor;
                $state->advanceCursor(self::TABLE, $cursor);
                $this->states->save($state);

                if ($result->returned < self::PAGE_SIZE) {
                    break; // alles abgeholt
                }
                if ($cursor === $previous) {
                    // Volle Seite, aber Merkmal unverändert: nächster Abruf würde dieselben
                    // Daten liefern → Schleife. Abbrechen und auffallen lassen.
                    $this->logger->warning('Kassen-Sync: Delta-Merkmal bewegt sich nicht — Lauf abgebrochen', [
                        'tenantId' => $tenantId, 'cursor' => $cursor,
                    ]);
                    break;
                }
                $since = null;
                $more  = $pages >= self::MAX_PAGES;
            }

            $state->recordSuccess($now, $more);
            $this->states->save($state);

            if ($skipped > 0) {
                $this->logger->warning('Kassen-Sync: unvollständige Belege übersprungen', [
                    'tenantId' => $tenantId, 'skipped' => $skipped,
                ]);
            }

            return SyncPosReceiptsResult::synced($pages, $written, $skipped, $more);
        } catch (PosAuthException $e) {
            $state->pauseForAuth($now, $e->getMessage());
            $this->states->save($state);
            $this->logger->warning('Kassen-Sync pausiert: Zugangsdaten abgelehnt', ['tenantId' => $tenantId, 'error' => $e->getMessage()]);

            return SyncPosReceiptsResult::failed($e->getMessage(), paused: true);
        } catch (PosException $e) {
            $state->recordFailure($now, $e->getMessage(), $e instanceof PosTransientException ? $e->retryAfterSeconds : null);
            $this->states->save($state);
            $level = $e instanceof PosProtocolException ? 'error' : 'warning';
            $this->logger->log($level, 'Kassen-Sync fehlgeschlagen', [
                'tenantId' => $tenantId,
                'error'    => $e->getMessage(),
                'failures' => $state->getConsecutiveFailures(),
                'nextSync' => $state->getNextSyncAt()?->format(\DATE_ATOM),
            ]);

            return SyncPosReceiptsResult::failed($e->getMessage());
        } catch (\Throwable $e) {
            // Unerwarteter Fehler (z. B. DB): wie vorübergehend behandeln — Backoff statt
            // Dauerschleife. Meldung nicht in den Zustand (könnte Interna enthalten).
            $state->recordFailure($now, 'Interner Fehler beim Übernehmen der Kassendaten.');
            try {
                $this->states->save($state);
            } catch (\Throwable) {
                // DB weg — Lock läuft nach LOCK_TTL ab, nächster Lauf versucht es erneut.
            }
            $this->logger->error('Kassen-Sync: unerwarteter Fehler', ['tenantId' => $tenantId, 'exception' => $e]);

            return SyncPosReceiptsResult::failed('Interner Fehler');
        } finally {
            try {
                $this->states->release($state);
            } catch (\Throwable) {
                // s. o. — Lock läuft von selbst ab
            }
        }
    }
}
