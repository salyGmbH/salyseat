<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Pos;

use App\Module\Pos\Application\PosClientFactory;
use App\Module\Pos\Application\SyncPosReceipts\SyncPosReceiptsHandler;
use App\Module\Pos\Domain\Entity\PosSyncState;
use App\Module\Pos\Domain\Exception\PosAuthException;
use App\Module\Pos\Domain\Exception\PosTransientException;
use App\Module\Pos\Domain\Gateway\PosReadClientInterface;
use App\Module\Pos\Domain\Gateway\PosReadResult;
use App\Module\Pos\Domain\Gateway\PosReceiptRow;
use App\Module\Pos\Infrastructure\Persistence\DoctrinePosReceiptRepository;
use App\Module\Pos\Infrastructure\Persistence\DoctrinePosSyncStateRepository;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Kassen-Sync eines Tenants: Delta-Merkmal wird nach jeder Seite gesichert,
 * keine Endlosschleife (Seitenlimit, stehendes Merkmal), Fehler führen zu
 * Backoff bzw. Pause — und der Lauf-Claim wird in jedem Fall wieder freigegeben.
 */
final class SyncPosReceiptsHandlerTest extends TestCase
{
    private Tenant $tenant;
    private PosSyncState $state;
    private \DateTimeImmutable $now;
    private DoctrinePosSyncStateRepository&MockObject $states;
    private Connection&MockObject $db;
    /** Anzahl an die Datenbank übergebener Belege */
    private int $upserted = 0;

    protected function setUp(): void
    {
        $this->tenant = new Tenant('Testrestaurant', 'testrestaurant');
        $this->state  = new PosSyncState($this->tenant);
        $this->now    = new \DateTimeImmutable('2026-12-07 12:00:00');

        $this->states = $this->createMock(DoctrinePosSyncStateRepository::class);
        $this->states->method('getOrCreate')->willReturn($this->state);

        $this->db = $this->createMock(Connection::class);
        $this->db->method('transactional')->willReturnCallback(fn (callable $fn) => $fn($this->db));
        $this->db->method('executeStatement')->willReturnCallback(function () {
            $this->upserted++;

            return 1;
        });
    }

    /**
     * Kasse als Fake: liefert der Reihe nach die vorgegebenen Ergebnisse
     * (PosReadResult oder Exception) und merkt sich jeden Aufruf.
     *
     * @param list<PosReadResult|\Throwable> $responses
     */
    private function client(array $responses): PosReadClientInterface
    {
        return new class($responses) implements PosReadClientInterface {
            /** @var list<array{cursor: ?string, since: ?\DateTimeImmutable, limit: int}> */
            public array $calls = [];

            public function __construct(private array $responses) {}

            public function readReceipts(?string $cursor, ?\DateTimeImmutable $since, int $limit): PosReadResult
            {
                $this->calls[] = ['cursor' => $cursor, 'since' => $since, 'limit' => $limit];
                $next = array_shift($this->responses) ?? throw new \LogicException('Mehr Abrufe als erwartet');
                if ($next instanceof \Throwable) {
                    throw $next;
                }

                return $next;
            }
        };
    }

    private function handler(?PosReadClientInterface $client): SyncPosReceiptsHandler
    {
        $factory = $this->createMock(PosClientFactory::class);
        $factory->method('forTenant')->willReturn($client);

        return new SyncPosReceiptsHandler($factory, $this->states, new DoctrinePosReceiptRepository($this->db), new NullLogger());
    }

    /** Seite mit $count Belegen; $returned = vom Server gemeldete Zeilenzahl (inkl. verworfener). */
    private function page(string $cursor, int $count, ?int $returned = null, int $skipped = 0): PosReadResult
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = new PosReceiptRow(
                externalId:    $cursor . '-' . $i,
                receiptNumber: 'R' . $i,
                status:        PosReceiptRow::STATUS_PAID,
                receiptAt:     new \DateTimeImmutable('2026-12-07 11:00'),
                changedAtUtc:  new \DateTimeImmutable('2026-12-07 10:00'),
                amountNet:     '10.0000',
                amountGross:   '11.9000',
                paymentMethod: 'Bar',
                posCustomerId: null,
                cashboxName:   'Kasse 1',
            );
        }

        return new PosReadResult($rows, $cursor, $returned ?? $count, $skipped);
    }

    private function fullPage(string $cursor): PosReadResult
    {
        return $this->page($cursor, 1, SyncPosReceiptsHandler::PAGE_SIZE);
    }

    private function expectClaimAndRelease(): void
    {
        $this->states->method('claim')->willReturn(true);
        $this->states->expects(self::once())->method('release')->with($this->state);
    }

    // ── Wann gar nicht abgerufen wird ────────────────────────────────────

    public function testNichtEingerichtetWirdUebersprungen(): void
    {
        $this->states->expects(self::never())->method('getOrCreate');

        $result = ($this->handler(null))($this->tenant, $this->now);

        self::assertSame('skipped', $result->outcome);
        self::assertSame('nicht eingerichtet', $result->message);
    }

    public function testNochNichtFaelligRuftKasseNichtAuf(): void
    {
        $this->state->recordSuccess($this->now->modify('-1 minute')); // nächster Lauf erst in 2 Min.
        $client = $this->client([]);
        $this->states->expects(self::never())->method('claim');

        $result = ($this->handler($client))($this->tenant, $this->now);

        self::assertSame('nicht fällig', $result->message);
        self::assertSame([], $client->calls);
    }

    public function testPausierterSyncRuftKasseNichtAuf(): void
    {
        $this->state->pauseForAuth($this->now->modify('-1 hour'), 'Login abgelehnt');
        $client = $this->client([]);

        $result = ($this->handler($client))($this->tenant, $this->now);

        self::assertSame('pausiert', $result->message);
        self::assertSame([], $client->calls);
    }

    public function testLaufenderSyncWirdNichtDoppeltGestartet(): void
    {
        $client = $this->client([]);
        $this->states->method('claim')->willReturn(false);
        $this->states->expects(self::never())->method('release'); // fremden Claim nicht freigeben

        $result = ($this->handler($client))($this->tenant, $this->now);

        self::assertSame('läuft bereits', $result->message);
        self::assertSame([], $client->calls);
    }

    // ── Normale Läufe ────────────────────────────────────────────────────

    public function testErstabrufHoltNur35TageUndSichertMerkmal(): void
    {
        $this->expectClaimAndRelease();
        $client = $this->client([$this->page('c1', 2)]);

        $result = ($this->handler($client))($this->tenant, $this->now);

        self::assertSame('synced', $result->outcome);
        self::assertSame(1, $result->pages);
        self::assertSame(2, $result->written);
        self::assertSame(2, $this->upserted);
        self::assertNull($client->calls[0]['cursor']);
        self::assertEquals(new \DateTimeImmutable('2026-11-02 00:00:00'), $client->calls[0]['since']);
        self::assertSame(SyncPosReceiptsHandler::PAGE_SIZE, $client->calls[0]['limit']);
        self::assertSame('c1', $this->state->cursor(SyncPosReceiptsHandler::TABLE));
        self::assertEquals($this->now->modify('+' . PosSyncState::INTERVAL_SECONDS . ' seconds'), $this->state->getNextSyncAt());
    }

    public function testFolgeabrufNutztGespeichertesMerkmalUndBlaettert(): void
    {
        $this->state->advanceCursor(SyncPosReceiptsHandler::TABLE, 'c0');
        $this->expectClaimAndRelease();
        $client = $this->client([$this->fullPage('c1'), $this->page('c2', 3)]);

        $result = ($this->handler($client))($this->tenant, $this->now);

        self::assertSame(2, $result->pages);
        self::assertFalse($result->morePending);
        self::assertSame(['c0', 'c1'], array_column($client->calls, 'cursor'));
        self::assertNull($client->calls[0]['since'], 'mit Merkmal kein Zeitfenster');
        self::assertSame('c2', $this->state->cursor(SyncPosReceiptsHandler::TABLE));
    }

    public function testHoechstensFuenfSeitenProLaufRestFolgtBald(): void
    {
        $this->expectClaimAndRelease();
        $client = $this->client(array_map(fn (int $i) => $this->fullPage('c' . $i), range(1, 6)));

        $result = ($this->handler($client))($this->tenant, $this->now);

        self::assertCount(SyncPosReceiptsHandler::MAX_PAGES, $client->calls);
        self::assertTrue($result->morePending);
        self::assertSame('c5', $this->state->cursor(SyncPosReceiptsHandler::TABLE));
        self::assertEquals($this->now->modify('+60 seconds'), $this->state->getNextSyncAt(), 'Rest schon nach 60 s statt 120 s');
    }

    public function testStehendesMerkmalBeiVollerSeiteBeendetDenLauf(): void
    {
        $this->expectClaimAndRelease();
        $client = $this->client([$this->fullPage('c1'), $this->fullPage('c1'), $this->fullPage('c1')]);

        $result = ($this->handler($client))($this->tenant, $this->now);

        self::assertCount(2, $client->calls, 'nach dem zweiten identischen Merkmal Schluss — sonst Endlosschleife');
        self::assertSame('synced', $result->outcome);
    }

    public function testVerworfeneBelegeWerdenGezaehlt(): void
    {
        $this->expectClaimAndRelease();
        $client = $this->client([$this->page('c1', 3, 5, skipped: 2)]);

        $result = ($this->handler($client))($this->tenant, $this->now);

        self::assertSame(3, $result->written);
        self::assertSame(2, $result->skipped);
    }

    // ── Fehler ───────────────────────────────────────────────────────────

    public function testAbgelehnteZugangsdatenPausierenDenSync(): void
    {
        $this->expectClaimAndRelease();
        $client = $this->client([new PosAuthException('Login abgelehnt')]);

        $result = ($this->handler($client))($this->tenant, $this->now);

        self::assertSame('failed', $result->outcome);
        self::assertTrue($result->paused);
        self::assertSame(PosSyncState::PAUSED_AUTH, $this->state->getPausedReason());
        self::assertFalse($this->state->isDue($this->now->modify('+1 day')), 'bleibt pausiert, bis Zugangsdaten neu gespeichert werden');
    }

    public function testVoruebergehenderFehlerFuehrtZuBackoffMitRetryAfter(): void
    {
        $this->expectClaimAndRelease();
        $client = $this->client([new PosTransientException('Zu viele Anfragen', retryAfterSeconds: 1800)]);

        $result = ($this->handler($client))($this->tenant, $this->now);

        self::assertSame('failed', $result->outcome);
        self::assertFalse($result->paused);
        self::assertSame(1, $this->state->getConsecutiveFailures());
        self::assertEquals($this->now->modify('+1800 seconds'), $this->state->getNextSyncAt(), 'Retry-After des Anbieters wird respektiert');
    }

    public function testMerkmalBereitsVerarbeiteterSeitenBleibtBeiFehlerErhalten(): void
    {
        $this->expectClaimAndRelease();
        $client = $this->client([$this->fullPage('c1'), new PosTransientException('Timeout')]);

        ($this->handler($client))($this->tenant, $this->now);

        self::assertSame('c1', $this->state->cursor(SyncPosReceiptsHandler::TABLE), 'nächster Lauf wiederholt nur die abgebrochene Seite');
        self::assertSame(1, $this->upserted);
    }

    public function testUnerwarteterFehlerWirftNichtUndVerraetKeineInterna(): void
    {
        $this->expectClaimAndRelease();
        $client = $this->client([$this->page('c1', 1)]);
        $this->db = $this->createMock(Connection::class);
        $this->db->method('transactional')->willThrowException(new \RuntimeException('SQLSTATE[HY000] geheimes Detail'));

        $result = ($this->handler($client))($this->tenant, $this->now);

        self::assertSame('failed', $result->outcome);
        self::assertSame('Interner Fehler', $result->message);
        self::assertStringNotContainsString('SQLSTATE', (string) $this->state->getLastError());
        self::assertSame(1, $this->state->getConsecutiveFailures());
    }
}
