<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Pos;

use App\Module\Pos\Domain\Entity\PosSyncState;
use App\Module\Tenant\Domain\Entity\Tenant;
use PHPUnit\Framework\TestCase;

/** Backoff/Pause — der Schutz davor, das Kassensystem mit Anfragen zu fluten. */
final class PosSyncStateTest extends TestCase
{
    private function state(): PosSyncState
    {
        $tenant = (new \ReflectionClass(Tenant::class))->newInstanceWithoutConstructor();

        return new PosSyncState($tenant);
    }

    public function testBackoffVerdoppeltSichUndIstGedeckelt(): void
    {
        self::assertSame(120, PosSyncState::backoffSeconds(1));
        self::assertSame(240, PosSyncState::backoffSeconds(2));
        self::assertSame(480, PosSyncState::backoffSeconds(3));
        self::assertSame(6 * 3600, PosSyncState::backoffSeconds(50));
        self::assertSame(6 * 3600, PosSyncState::backoffSeconds(PHP_INT_MAX));
    }

    public function testFehlerVerschiebtNaechstenAbruf(): void
    {
        $now = new \DateTimeImmutable('2026-12-05 12:00:00');
        $s   = $this->state();

        $s->recordFailure($now, 'HTTP 503');
        $s->recordFailure($now, 'HTTP 503');
        $s->recordFailure($now, 'HTTP 503');

        self::assertFalse($s->isDue($now->modify('+7 minutes')));
        self::assertTrue($s->isDue($now->modify('+8 minutes')));
    }

    public function testRetryAfterVomServerWirdRespektiert(): void
    {
        $now = new \DateTimeImmutable('2026-12-05 12:00:00');
        $s   = $this->state();

        $s->recordFailure($now, 'HTTP 429', retryAfterSeconds: 1800);

        self::assertFalse($s->isDue($now->modify('+29 minutes')));
    }

    public function testAuthFehlerPausiertBisZumReset(): void
    {
        $now = new \DateTimeImmutable('2026-12-05 12:00:00');
        $s   = $this->state();

        $s->pauseForAuth($now, 'abgelehnt');
        self::assertFalse($s->isDue($now->modify('+30 days')));

        $s->reset(resetCursors: false);
        self::assertTrue($s->isDue($now));
    }

    public function testErfolgSetztFehlerZurueckUndPlantNaechstenLauf(): void
    {
        $now = new \DateTimeImmutable('2026-12-05 12:00:00');
        $s   = $this->state();
        $s->recordFailure($now, 'x');

        $s->recordSuccess($now);

        self::assertSame(0, $s->getConsecutiveFailures());
        self::assertNull($s->getLastError());
        self::assertFalse($s->isDue($now->modify('+1 minute')));
        self::assertTrue($s->isDue($now->modify('+2 minutes')));
    }

    public function testKontowechselVerwirftDeltaMerkmal(): void
    {
        $s = $this->state();
        $s->advanceCursor('sd_receipts', 'abc');

        $s->reset(resetCursors: false);
        self::assertSame('abc', $s->cursor('sd_receipts'));

        $s->reset(resetCursors: true);
        self::assertNull($s->cursor('sd_receipts'));
    }
}
