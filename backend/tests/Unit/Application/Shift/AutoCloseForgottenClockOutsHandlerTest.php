<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Shift;

use App\Module\Shift\Application\Command\AutoCloseForgottenClockOuts\AutoCloseForgottenClockOutsHandler;
use App\Module\Shift\Domain\Entity\ShiftEntry;
use App\Module\Shift\Domain\Entity\ShiftSettings;
use App\Module\Shift\Domain\Entity\TimeClockEntry;
use App\Module\Shift\Domain\Repository\ShiftEntryRepositoryInterface;
use App\Module\Shift\Domain\Repository\TimeClockEntryRepositoryInterface;
use App\Module\Shift\Infrastructure\Persistence\TimeClockLock;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Hintergrund-Job (alle 15 Min.): beendet nur wirklich vergessene Stempelungen —
 * nach der Höchstdauer UND nach dem geplanten Schichtende — und fasst nichts an,
 * was der Mitarbeiter inzwischen selbst ausgestempelt hat.
 */
final class AutoCloseForgottenClockOutsHandlerTest extends TestCase
{
    private Tenant $tenant;
    private ?ShiftSettings $settings;
    /** @var list<ShiftEntry> */
    private array $plan = [];
    private bool $lockFree = true;
    private EntityManagerInterface&MockObject $em;
    private Connection&MockObject $dbal;
    private int $flushes = 0;

    protected function setUp(): void
    {
        $this->tenant   = new Tenant('Testrestaurant', 'testrestaurant');
        $this->settings = new ShiftSettings($this->tenant); // Standard: 720 Min. = 12 Std.

        $repo = $this->createMock(EntityRepository::class);
        $repo->method('findOneBy')->willReturnCallback(fn () => $this->settings);

        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method('getRepository')->with(ShiftSettings::class)->willReturn($repo);
        $this->em->method('flush')->willReturnCallback(function () { $this->flushes++; });

        $this->dbal = $this->createMock(Connection::class);
        $this->dbal->method('fetchOne')->willReturnCallback(fn () => $this->lockFree ? 1 : 0);
    }

    /** @param list<TimeClockEntry> $open */
    private function autoClose(array $open, string $now): int
    {
        $entries = $this->createMock(TimeClockEntryRepositoryInterface::class);
        $entries->method('findOpenClockedInBefore')->willReturnCallback(function (\DateTimeImmutable $before) use ($open, $now) {
            self::assertEquals((new \DateTimeImmutable($now))->modify('-360 minutes'), $before, 'nur Einträge älter als die kleinste Höchstdauer (6 Std.)');

            return $open;
        });

        $shifts = $this->createMock(ShiftEntryRepositoryInterface::class);
        $shifts->method('findByTenantAndDateRange')->willReturnCallback(fn () => $this->plan);

        $handler = new AutoCloseForgottenClockOutsHandler($this->em, $entries, $shifts, new TimeClockLock($this->dbal), new NullLogger());

        return $handler(new \DateTimeImmutable($now));
    }

    private function clockIn(string $at, string $employee = 'emp-1'): TimeClockEntry
    {
        return new TimeClockEntry($this->tenant, $employee, new \DateTimeImmutable($at));
    }

    private function planned(string $date, string $start, string $end, string $employee = 'emp-1', string $type = 'early'): void
    {
        $this->plan[] = new ShiftEntry($this->tenant, $employee, new \DateTimeImmutable($date), $type, $start, $end);
    }

    // ── Ohne Schichtplan: Höchstdauer ────────────────────────────────────

    public function testVorAblaufDerHoechstdauerBleibtDerEintragOffen(): void
    {
        $entry = $this->clockIn('2026-12-07 07:00');

        self::assertSame(0, $this->autoClose([$entry], '2026-12-07 18:59'));
        self::assertTrue($entry->isOpen());
        self::assertSame(0, $this->flushes);
    }

    public function testNachDerHoechstdauerEndeGleichEinstempelnPlusHoechstdauer(): void
    {
        $entry = $this->clockIn('2026-12-07 07:00');

        self::assertSame(1, $this->autoClose([$entry], '2026-12-07 19:05'));
        self::assertEquals(new \DateTimeImmutable('2026-12-07 19:00'), $entry->getClockOutAt());
        self::assertSame(TimeClockEntry::AUTO_CLOSE_MAX_DURATION, $entry->getAutoCloseReason());
        self::assertTrue($entry->needsReview(), 'automatisch gesetzte Zeit ist nur eine Annahme');
        self::assertSame(1, $this->flushes);
    }

    public function testEingestellteHoechstdauerDesTenantsGilt(): void
    {
        $this->settings->setAutoCloseAfterMinutes(480); // 8 Std.
        $entry = $this->clockIn('2026-12-07 07:00');

        self::assertSame(1, $this->autoClose([$entry], '2026-12-07 15:10'));
        self::assertEquals(new \DateTimeImmutable('2026-12-07 15:00'), $entry->getClockOutAt());
    }

    public function testOhneEinstellungenGeltenZwoelfStunden(): void
    {
        $this->settings = null;
        $entry = $this->clockIn('2026-12-07 07:00');

        self::assertSame(0, $this->autoClose([$entry], '2026-12-07 18:00'));
        self::assertSame(1, $this->autoClose([$entry], '2026-12-07 19:00'));
    }

    public function testAbgeschaltetFasstNichtsAn(): void
    {
        $this->settings->setAutoCloseAfterMinutes(0);
        $this->dbal->expects(self::never())->method('fetchOne'); // nicht mal sperren
        $entry = $this->clockIn('2026-12-05 07:00');

        self::assertSame(0, $this->autoClose([$entry], '2026-12-07 12:00'));
        self::assertTrue($entry->isOpen());
    }

    // ── Mit Schichtplan ──────────────────────────────────────────────────

    public function testGeplantesSchichtendeWirdAlsEndeGesetzt(): void
    {
        $this->planned('2026-12-07', '07:00', '15:00');
        $entry = $this->clockIn('2026-12-07 06:50'); // 10 Min. zu früh gekommen

        self::assertSame(1, $this->autoClose([$entry], '2026-12-07 19:00'));
        self::assertEquals(new \DateTimeImmutable('2026-12-07 15:00'), $entry->getClockOutAt());
        self::assertSame(TimeClockEntry::AUTO_CLOSE_PLANNED_END, $entry->getAutoCloseReason());
    }

    public function testLangeGeplanteSchichtWirdNichtVorzeitigBeendet(): void
    {
        $this->settings->setAutoCloseAfterMinutes(360);
        $this->planned('2026-12-07', '10:00', '23:30'); // Bankett: 13,5 Std. geplant
        $entry = $this->clockIn('2026-12-07 10:00');

        self::assertSame(0, $this->autoClose([$entry], '2026-12-07 22:00'), 'Höchstdauer überschritten, aber Schicht läuft laut Plan noch');
        self::assertTrue($entry->isOpen());

        self::assertSame(1, $this->autoClose([$entry], '2026-12-07 23:45'));
        self::assertEquals(new \DateTimeImmutable('2026-12-07 23:30'), $entry->getClockOutAt());
    }

    public function testNachtschichtVomVortagWirdErkannt(): void
    {
        $this->settings->setAutoCloseAfterMinutes(360);
        $this->planned('2026-12-07', '22:00', '06:00');  // Mo 22 Uhr bis Di 6 Uhr
        $entry = $this->clockIn('2026-12-08 00:30');     // erst nach Mitternacht eingestempelt

        self::assertSame(1, $this->autoClose([$entry], '2026-12-08 07:00'));
        self::assertEquals(new \DateTimeImmutable('2026-12-08 06:00'), $entry->getClockOutAt());
        self::assertSame(TimeClockEntry::AUTO_CLOSE_PLANNED_END, $entry->getAutoCloseReason());
    }

    public function testSchichtenAndererMitarbeiterUndAbwesenheitenZaehlenNicht(): void
    {
        $this->planned('2026-12-07', '07:00', '23:00', 'emp-2');               // Kollegin
        $this->planned('2026-12-07', '07:00', '23:00', 'emp-1', 'vacation');   // Urlaub ist keine Schicht
        $entry = $this->clockIn('2026-12-07 07:00');

        self::assertSame(1, $this->autoClose([$entry], '2026-12-07 19:05'));
        self::assertSame(TimeClockEntry::AUTO_CLOSE_MAX_DURATION, $entry->getAutoCloseReason());
    }

    // ── Gleichzeitigkeit ────────────────────────────────────────────────

    public function testInzwischenSelbstAusgestempeltBleibtUnangetastet(): void
    {
        $entry = $this->clockIn('2026-12-07 07:00');
        // Zwischen Abfrage und Lock stempelt der Mitarbeiter selbst aus — refresh lädt diesen Stand.
        $this->em->method('refresh')->willReturnCallback(fn (TimeClockEntry $e) => $e->clockOut(new \DateTimeImmutable('2026-12-07 19:02')));
        $this->dbal->expects(self::once())->method('executeStatement')->with(self::stringContains('RELEASE_LOCK'));

        self::assertSame(0, $this->autoClose([$entry], '2026-12-07 19:05'));
        self::assertEquals(new \DateTimeImmutable('2026-12-07 19:02'), $entry->getClockOutAt(), 'echte Zeit bleibt');
        self::assertFalse($entry->needsReview());
    }

    public function testBelegterLockUeberspringtDenEintrag(): void
    {
        $this->lockFree = false;
        $this->dbal->expects(self::never())->method('executeStatement');
        $entry = $this->clockIn('2026-12-07 07:00');

        self::assertSame(0, $this->autoClose([$entry], '2026-12-07 20:00'));
        self::assertTrue($entry->isOpen(), 'nächster Lauf in 15 Min. versucht es erneut');
    }

    public function testMehrereEintraegeWerdenEinzelnBewertet(): void
    {
        $forgotten = $this->clockIn('2026-12-07 06:00', 'emp-1');
        $running   = $this->clockIn('2026-12-07 12:00', 'emp-2');
        $this->dbal->expects(self::exactly(2))->method('executeStatement'); // jeder Lock wird wieder frei

        self::assertSame(1, $this->autoClose([$forgotten, $running], '2026-12-07 18:30'));
        self::assertFalse($forgotten->isOpen());
        self::assertTrue($running->isOpen());
    }
}
