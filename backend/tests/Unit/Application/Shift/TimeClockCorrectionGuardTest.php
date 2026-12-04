<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Shift;

use App\Module\Shift\Application\TimeClockCorrectionGuard;
use App\Module\Shift\Application\TimeClockEntryNotFound;
use App\Module\Shift\Domain\Entity\TimeClockEntry;
use App\Module\Shift\Domain\Repository\TimeClockEntryRepositoryInterface;
use App\Module\Shift\Infrastructure\Persistence\TimeClockLock;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Nachträgliche Änderungen an Stempelzeiten: nur Einträge des eigenen Tenants,
 * immer unter dem Mitarbeiter-Lock (der Lock wird auch bei Fehlern wieder frei)
 * und ohne Überschneidung mit anderen Einträgen desselben Mitarbeiters.
 */
final class TimeClockCorrectionGuardTest extends TestCase
{
    private Tenant $tenant;
    private TimeClockEntry $entry;
    private TimeClockEntryRepositoryInterface&MockObject $repo;
    private Connection&MockObject $dbal;

    protected function setUp(): void
    {
        $this->tenant = new Tenant('Testrestaurant', 'testrestaurant');
        $this->entry  = new TimeClockEntry($this->tenant, 'emp-1', new \DateTimeImmutable('2026-12-07 07:00'));
        $this->entry->clockOut(new \DateTimeImmutable('2026-12-07 15:00'));

        $this->repo = $this->createMock(TimeClockEntryRepositoryInterface::class);
        $this->dbal = $this->createMock(Connection::class);
    }

    private function guard(): TimeClockCorrectionGuard
    {
        return new TimeClockCorrectionGuard($this->repo, new TimeClockLock($this->dbal));
    }

    private function tenantId(): string
    {
        return $this->tenant->getId()->toRfc4122();
    }

    private function lockAvailable(bool $available): void
    {
        $this->dbal->method('fetchOne')->willReturnCallback(function (string $sql, array $params) use ($available) {
            self::assertStringContainsString('GET_LOCK', $sql);
            self::assertSame(TimeClockLock::nameFor($this->tenantId(), 'emp-1'), $params[0], 'Lock pro Mitarbeiter, gleicher Name wie Ein-/Auschecken');

            return $available ? 1 : 0;
        });
    }

    public function testUngueltigeIdWirdAlsNichtGefundenBehandelt(): void
    {
        $this->repo->expects(self::never())->method('findOneForTenant');
        $this->dbal->expects(self::never())->method('fetchOne');

        $this->expectException(TimeClockEntryNotFound::class);
        $this->guard()->withLockedEntry($this->tenantId(), 'keine-uuid', fn () => self::fail('darf nicht laufen'));
    }

    public function testEintragEinesAnderenTenantsWirdNichtGefunden(): void
    {
        $entryId = $this->entry->getId()->toRfc4122();
        $this->repo->expects(self::once())->method('findOneForTenant')
            ->with(
                self::callback(fn (Uuid $t) => $t->toRfc4122() === $this->tenantId()),
                self::callback(fn (Uuid $e) => $e->toRfc4122() === $entryId),
            )
            ->willReturn(null); // Repository sucht tenant-gebunden → fremder Eintrag = null
        $this->dbal->expects(self::never())->method('fetchOne');

        $this->expectException(TimeClockEntryNotFound::class);
        $this->guard()->withLockedEntry($this->tenantId(), $entryId, fn () => self::fail('darf nicht laufen'));
    }

    public function testAenderungLaeuftUnterLockUndGibtLockFrei(): void
    {
        $this->repo->method('findOneForTenant')->willReturn($this->entry);
        $this->lockAvailable(true);
        $this->dbal->expects(self::once())->method('executeStatement')
            ->with(self::stringContains('RELEASE_LOCK'), [TimeClockLock::nameFor($this->tenantId(), 'emp-1')]);

        $result = $this->guard()->withLockedEntry($this->tenantId(), $this->entry->getId()->toRfc4122(), function (TimeClockEntry $e) {
            self::assertSame($this->entry, $e);

            return 'geändert';
        });

        self::assertSame('geändert', $result);
    }

    public function testLockWirdAuchBeiFehlerInDerAenderungFreigegeben(): void
    {
        $this->repo->method('findOneForTenant')->willReturn($this->entry);
        $this->lockAvailable(true);
        $this->dbal->expects(self::once())->method('executeStatement')->with(self::stringContains('RELEASE_LOCK'));

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Ende vor Beginn');
        $this->guard()->withLockedEntry($this->tenantId(), $this->entry->getId()->toRfc4122(), function () {
            throw new \DomainException('Ende vor Beginn');
        });
    }

    public function testBelegterLockBrichtOhneAenderungAb(): void
    {
        $this->repo->method('findOneForTenant')->willReturn($this->entry);
        $this->lockAvailable(false);
        $this->dbal->expects(self::never())->method('executeStatement'); // nichts freigeben, was nicht gehalten wird

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('stark ausgelastet');
        $this->guard()->withLockedEntry($this->tenantId(), $this->entry->getId()->toRfc4122(), fn () => self::fail('darf nicht laufen'));
    }

    public function testOhneUeberschneidungKeinFehler(): void
    {
        $from = new \DateTimeImmutable('2026-12-07 07:00');
        $to   = new \DateTimeImmutable('2026-12-07 16:00');
        $this->repo->expects(self::once())->method('findOverlapping')
            ->with($this->tenant->getId(), 'emp-1', $from, $to, $this->entry->getId()) // eigener Eintrag ausgenommen
            ->willReturn([]);

        $this->guard()->assertNoOverlap($this->entry, $from, $to);
        $this->addToAssertionCount(1);
    }

    public function testUeberschneidungNenntDenAnderenEintrag(): void
    {
        $other = new TimeClockEntry($this->tenant, 'emp-1', new \DateTimeImmutable('2026-12-07 15:30'));
        $other->clockOut(new \DateTimeImmutable('2026-12-07 22:00'));
        $this->repo->method('findOverlapping')->willReturn([$other]);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Überschneidet sich mit einem anderen Eintrag (07.12. 15:30 – 22:00).');
        $this->guard()->assertNoOverlap($this->entry, new \DateTimeImmutable('2026-12-07 07:00'), new \DateTimeImmutable('2026-12-07 16:00'));
    }

    public function testUeberschneidungMitLaufendemEintrag(): void
    {
        $open = new TimeClockEntry($this->tenant, 'emp-1', new \DateTimeImmutable('2026-12-07 15:30'));
        $this->repo->method('findOverlapping')->willReturn([$open]);

        $this->expectExceptionMessage('(07.12. 15:30 – läuft)');
        $this->guard()->assertNoOverlap($this->entry, new \DateTimeImmutable('2026-12-07 07:00'), new \DateTimeImmutable('2026-12-07 16:00'));
    }
}
