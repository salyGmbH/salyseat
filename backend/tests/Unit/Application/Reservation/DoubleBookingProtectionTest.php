<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Reservation;

use App\Messenger\Message\SendCancellationEmail;
use App\Module\Availability\Domain\Entity\TableBlock;
use App\Module\Availability\Infrastructure\Persistence\DoctrineTableBlockRepository;
use App\Module\Payment\Application\ReservationPaymentReleaser;
use App\Module\Payment\Domain\Gateway\PaymentGatewayInterface;
use App\Module\Reservation\Application\Command\CancelReservation\CancelReservationCommand;
use App\Module\Reservation\Application\Command\CancelReservation\CancelReservationHandler;
use App\Module\Reservation\Application\Command\ConfirmReservation\ConfirmReservationCommand;
use App\Module\Reservation\Application\Command\ConfirmReservation\ConfirmReservationHandler;
use App\Module\Reservation\Application\Command\MarkNoShow\MarkNoShowCommand;
use App\Module\Reservation\Application\Command\MarkNoShow\MarkNoShowHandler;
use App\Module\Reservation\Application\Command\ReopenReservation\ReopenReservationCommand;
use App\Module\Reservation\Application\Command\ReopenReservation\ReopenReservationHandler;
use App\Module\Reservation\Application\Command\UpdateReservation\UpdateReservationCommand;
use App\Module\Reservation\Application\Command\UpdateReservation\UpdateReservationHandler;
use App\Module\Reservation\Application\Service\ReservationSlotGuard;
use App\Module\Reservation\Application\Service\TableOccupancy;
use App\Module\Reservation\Application\Service\VenueBookingLock;
use App\Module\Reservation\Domain\Entity\Guest;
use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Reservation\Domain\Exception\TableUnavailableException;
use App\Module\Reservation\Domain\Repository\ReservationRepositoryInterface;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Venue\Domain\Entity\Venue;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Doppelbuchungs-Schutz und Statusübergänge beim Bearbeiten, Bestätigen und
 * Wieder-Öffnen einer Reservierung sowie bei No-Show und Gast-Storno.
 */
final class DoubleBookingProtectionTest extends TestCase
{
    private Tenant $tenant;
    private Venue $venue;
    private Venue $otherVenue;
    /** @var array<int, array{sql: string, params: array}> */
    private array $queries = [];
    /** @var list<string> */
    private array $lockCalls = [];
    /** Tische, die die "DB" als belegt zurückmeldet. */
    private array $bookedRows = [];
    private bool $lockAvailable = true;
    private Connection&MockObject $dbal;
    private ReservationRepositoryInterface&MockObject $repo;
    private DoctrineTableBlockRepository&MockObject $blocks;

    protected function setUp(): void
    {
        $this->tenant     = new Tenant('Restaurant', 'restaurant');
        $this->venue      = new Venue($this->tenant, 'Saal', 'restaurant');
        $this->otherVenue = new Venue($this->tenant, 'Terrasse', 'restaurant');

        $this->dbal = $this->createMock(Connection::class);
        $this->dbal->method('fetchOne')->willReturnCallback(function (string $sql, array $params = []) {
            if (str_contains($sql, 'GET_LOCK')) {
                $this->lockCalls[] = 'get:' . $params[0];

                return $this->lockAvailable ? 1 : 0;
            }
            $this->queries[] = ['sql' => $sql, 'params' => $params];

            return false; // kein Raum-Block
        });
        $this->dbal->method('executeStatement')->willReturnCallback(function (string $sql, array $params = []) {
            if (str_contains($sql, 'RELEASE_LOCK')) {
                $this->lockCalls[] = 'release:' . $params[0];
            }

            return 1;
        });
        $this->dbal->method('fetchAllAssociative')->willReturnCallback(function (string $sql, array $params = []) {
            $this->queries[] = ['sql' => $sql, 'params' => $params];

            return $this->bookedRows;
        });

        $this->blocks = $this->createMock(DoctrineTableBlockRepository::class);
        $this->blocks->method('findByVenueAndTable')->willReturn([]);

        $this->repo = $this->createMock(ReservationRepositoryInterface::class);
    }

    private function lock(): VenueBookingLock
    {
        return new VenueBookingLock($this->dbal, new NullLogger());
    }

    private function guard(): ReservationSlotGuard
    {
        return new ReservationSlotGuard(new TableOccupancy($this->dbal, $this->blocks, new NullLogger()));
    }

    private function reservation(string $status = 'confirmed', ?int $table = 5, ?Venue $venue = null): Reservation
    {
        $r = new Reservation(
            venue:      $venue ?? $this->venue,
            guestName:  'Max Mustermann',
            guestEmail: 'max@example.com',
            partySize:  2,
            startsAt:   new \DateTimeImmutable('2026-11-30 19:00:00'),
            endsAt:     new \DateTimeImmutable('2026-11-30 21:00:00'),
        );
        $r->setTableNumber($table);
        match ($status) {
            'confirmed' => $r->confirm(),
            'completed' => $r->complete(),
            'cancelled' => $r->cancel(),
            'no_show'   => $r->markAsNoShow(),
            'seated'    => $r->seat(),
            default     => null,
        };
        $this->repo->method('findById')->willReturn($r);

        return $r;
    }

    private function em(?Venue $findVenue = null): EntityManagerInterface
    {
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('find')->willReturn($findVenue);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);

        return $em;
    }

    private function update(Reservation $r, array $args = [], ?Venue $findVenue = null): Reservation
    {
        $handler = new UpdateReservationHandler($this->repo, $this->em($findVenue), $this->lock(), $this->guard());

        return $handler(new UpdateReservationCommand(
            $r->getId()->toRfc4122(),
            $this->tenant->getId()->toRfc4122(),
            ...$args,
        ));
    }

    private function occupancyQueries(): int
    {
        return count(array_filter($this->queries, static fn (array $q): bool => str_contains($q['sql'], 'FROM reservations')));
    }

    // ── Bearbeiten ───────────────────────────────────────────────────────────

    public function testMovingToATakenTableIsRejectedAndLockIsReleased(): void
    {
        $r = $this->reservation('confirmed', table: 5);
        $this->bookedRows = [['tableNumber' => 7, 'tableIds' => null]];
        $this->repo->expects(self::never())->method('save');

        try {
            $this->update($r, ['tableNumber' => 7]);
            self::fail('Doppelbelegung wurde nicht erkannt.');
        } catch (TableUnavailableException $e) {
            self::assertStringContainsString('#7', $e->getMessage());
        }

        self::assertSame(5, $r->getTableNumber(), 'Reservierung darf unverändert bleiben');
        $id = 'reservation_create:' . $this->venue->getId()->toRfc4122();
        self::assertSame(['get:' . $id, 'release:' . $id], $this->lockCalls, 'Lock muss gehalten UND wieder freigegeben werden');
    }

    public function testMovingToAFreeTableWorks(): void
    {
        $r = $this->reservation('confirmed', table: 5);
        $this->bookedRows = [['tableNumber' => 3, 'tableIds' => null]];
        $this->repo->expects(self::once())->method('save');

        $this->update($r, ['tableNumber' => 7]);

        self::assertSame(7, $r->getTableNumber());
    }

    public function testOwnReservationIsExcludedFromTheOverlapCheck(): void
    {
        $r = $this->reservation('confirmed', table: 5);

        $this->update($r, ['startsAt' => new \DateTimeImmutable('2026-11-30 20:00:00')]);

        $q = array_values(array_filter($this->queries, static fn ($q) => str_contains($q['sql'], 'FROM reservations')))[0];
        self::assertSame($r->getId()->toRfc4122(), $q['params']['excludeId']);
        self::assertStringContainsString('checked_out_at', $q['sql'], 'früh ausgecheckte Reservierungen geben den Tisch frei');
    }

    public function testRenamingDoesNotTriggerAnOverlapCheck(): void
    {
        $r = $this->reservation('confirmed', table: 5);
        $this->bookedRows = [['tableNumber' => 5, 'tableIds' => null]]; // Altbestand mit Überschneidung

        $this->update($r, ['guestName' => 'Erika Muster', 'guestNotes' => 'Fensterplatz']);

        self::assertSame(0, $this->occupancyQueries());
        self::assertSame('Erika Muster', $r->getGuestName());
    }

    public function testFinishedReservationsAreNotChecked(): void
    {
        $r = $this->reservation('completed', table: 5);
        $this->bookedRows = [['tableNumber' => 7, 'tableIds' => null]];

        $this->update($r, ['tableNumber' => 7]);

        self::assertSame(7, $r->getTableNumber());
    }

    public function testCleanupBufferWidensTheCheckedWindow(): void
    {
        $this->tenant->setUiSettings(['reservationTiming' => ['cleanupEnabled' => true, 'cleanupMinutes' => 15]]);
        $r = $this->reservation('confirmed', table: 5);

        $this->update($r, ['tableNumber' => 7]);

        $q = array_values(array_filter($this->queries, static fn ($q) => str_contains($q['sql'], 'FROM reservations')))[0];
        self::assertSame('2026-11-30 18:45:00', $q['params']['startsAt']);
        self::assertSame('2026-11-30 21:15:00', $q['params']['endsAt']);
    }

    public function testBlockedTableIsRejected(): void
    {
        $r = $this->reservation('confirmed', table: 5);
        $block = $this->createStub(TableBlock::class);
        $block->method('overlaps')->willReturn(true);
        $blocks = $this->createMock(DoctrineTableBlockRepository::class);
        $blocks->method('findByVenueAndTable')->willReturn([$block]);
        $this->blocks = $blocks;

        $this->expectException(TableUnavailableException::class);
        $this->expectExceptionMessage('gesperrt');
        $this->update($r, ['tableNumber' => 7]);
    }

    public function testLockTimeoutRejectsAndSavesNothing(): void
    {
        $r = $this->reservation('confirmed', table: 5);
        $this->lockAvailable = false;
        $this->repo->expects(self::never())->method('save');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('ausgelastet');
        $this->update($r, ['tableNumber' => 7]);
    }

    public function testMovingToAnotherVenueDropsTheOldTableAssignment(): void
    {
        $r = $this->reservation('confirmed', table: 5);

        $this->update($r, ['venueId' => $this->otherVenue->getId()->toRfc4122()], findVenue: $this->otherVenue);

        self::assertNull($r->getTableNumber(), 'Tisch #5 des alten Raums darf nicht mitwandern');
        self::assertNull($r->getTableIds());
        self::assertSame($this->otherVenue->getId()->toRfc4122(), $r->getVenue()->getId()->toRfc4122());
        self::assertContains('get:reservation_create:' . $this->otherVenue->getId()->toRfc4122(), $this->lockCalls, 'Ziel-Venue wird gesperrt');
    }

    public function testMovingToAnotherVenueWithANewTableChecksTheTargetVenue(): void
    {
        $r = $this->reservation('confirmed', table: 5);
        $this->bookedRows = [['tableNumber' => 2, 'tableIds' => null]];

        $this->expectException(TableUnavailableException::class);
        $this->update($r, ['venueId' => $this->otherVenue->getId()->toRfc4122(), 'tableNumber' => 2], findVenue: $this->otherVenue);
    }

    // ── Bestätigen / Wieder-Öffnen ───────────────────────────────────────────

    private function confirm(Reservation $r): Reservation
    {
        return (new ConfirmReservationHandler($this->repo, $this->lock(), $this->guard()))(
            new ConfirmReservationCommand($r->getId()->toRfc4122(), $this->tenant->getId()->toRfc4122()),
        );
    }

    private function reopen(Reservation $r): Reservation
    {
        return (new ReopenReservationHandler($this->repo, $this->lock(), $this->guard()))(
            new ReopenReservationCommand($r->getId()->toRfc4122(), $this->tenant->getId()->toRfc4122()),
        );
    }

    public function testNormalConfirmationNeedsNoOccupancyCheck(): void
    {
        $r = $this->reservation('pending', table: 5);
        $this->bookedRows = [['tableNumber' => 5, 'tableIds' => null]];

        $this->confirm($r);

        self::assertSame('confirmed', $r->getStatus());
        self::assertSame(0, $this->occupancyQueries());
        self::assertSame([], $this->lockCalls);
    }

    public function testReactivatingACompletedReservationWhoseTableWasTakenIsRejected(): void
    {
        $r = $this->reservation('completed', table: 5);
        $this->bookedRows = [['tableNumber' => 5, 'tableIds' => null]];
        $this->repo->expects(self::never())->method('save');

        $this->expectException(TableUnavailableException::class);
        $this->confirm($r);
    }

    public function testReactivatingACompletedReservationWithFreeTableWorks(): void
    {
        $r = $this->reservation('completed', table: 5);

        $this->confirm($r);

        self::assertSame('confirmed', $r->getStatus());
    }

    public function testReopenCancelledReservationWhoseTableWasTakenIsRejected(): void
    {
        $r = $this->reservation('cancelled', table: 5);
        $this->bookedRows = [['tableNumber' => 5, 'tableIds' => null]];

        $this->expectException(TableUnavailableException::class);
        $this->reopen($r);
    }

    public function testReopenWithoutTableNeedsNoCheck(): void
    {
        $r = $this->reservation('cancelled', table: null);
        $this->bookedRows = [['tableNumber' => 5, 'tableIds' => null]];

        $this->reopen($r);

        self::assertSame('pending', $r->getStatus());
    }

    public function testActiveReservationCannotBeReopened(): void
    {
        foreach (['confirmed', 'seated', 'pending'] as $status) {
            $this->setUp();
            $r = $this->reservation($status, table: 5);

            try {
                $this->reopen($r);
                self::fail("$status darf nicht 'wieder geöffnet' werden");
            } catch (\DomainException $e) {
                self::assertStringContainsString('bereits aktiv', $e->getMessage());
            }
            self::assertSame($status, $r->getStatus());
        }
    }

    public function testReopeningANoShowRevertsTheGuestCounter(): void
    {
        $r = $this->reservation('no_show', table: null);
        $guest = new Guest($this->tenant, 'Max', 'max@example.com');
        $guest->incrementNoShows();
        $guest->incrementNoShows();
        $r->setGuest($guest);

        $this->reopen($r);

        self::assertSame(1, $guest->getNoShowCount());
    }

    // ── No-Show ──────────────────────────────────────────────────────────────

    private ?MessageBusInterface $noShowBus = null;

    private function noShow(Reservation $r): Reservation
    {
        $bus = $this->noShowBus ??= $this->createStub(MessageBusInterface::class);
        $handler = new MarkNoShowHandler($this->repo, $this->em(), $bus, new NullLogger());

        return $handler(new MarkNoShowCommand($r->getId()->toRfc4122(), $this->tenant->getId()->toRfc4122()));
    }

    public function testMarkingNoShowTwiceCountsOnlyOnce(): void
    {
        $r = $this->reservation('confirmed', table: 5);
        $guest = new Guest($this->tenant, 'Max', 'max@example.com');
        $r->setGuest($guest);

        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturn(new Envelope(new \stdClass())); // No-Show-Mail nur EINMAL
        $this->noShowBus = $bus;

        $this->noShow($r);
        $this->noShow($r);
        $this->noShow($r);

        self::assertSame('no_show', $r->getStatus());
        self::assertSame(1, $guest->getNoShowCount());
    }

    public function testGuestWhoAlreadyArrivedCannotBeMarkedNoShow(): void
    {
        foreach (['seated', 'completed'] as $status) {
            $this->setUp();
            $r = $this->reservation($status, table: 5);

            try {
                $this->noShow($r);
                self::fail("$status darf nicht als No-Show markiert werden");
            } catch (\DomainException) {
                self::assertSame($status, $r->getStatus());
            }
        }
    }

    // ── Gast-Storno ──────────────────────────────────────────────────────────

    private function guestCancel(Reservation $r): Reservation
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturn(new Envelope(new \stdClass()));
        $releaser = new ReservationPaymentReleaser($this->createStub(PaymentGatewayInterface::class), new NullLogger());
        $this->repo->method('findByToken')->willReturn($r);

        return (new CancelReservationHandler($this->repo, $bus, new NullLogger(), $releaser))(new CancelReservationCommand($r->getToken()));
    }

    public function testGuestCanCancelOpenReservations(): void
    {
        foreach (['pending', 'confirmed'] as $status) {
            $this->setUp();
            $r = $this->reservation($status);
            $this->guestCancel($r);
            self::assertSame('cancelled', $r->getStatus());
        }
    }

    public function testGuestCannotRewriteHistoryViaCancelLink(): void
    {
        foreach (['seated', 'completed', 'no_show'] as $status) {
            $this->setUp();
            $r = $this->reservation($status);

            try {
                $this->guestCancel($r);
                self::fail("$status darf nicht per Gast-Link storniert werden");
            } catch (\DomainException $e) {
                self::assertStringContainsString('nicht mehr online storniert', $e->getMessage());
            }
            self::assertSame($status, $r->getStatus());
        }
    }

    public function testCancellationDeadlineIsEnforcedWhenEnabled(): void
    {
        $this->tenant->setUiSettings(['widgetFunctional' => ['onlineStornierung' => true, 'onlineStornierungMinuten' => 120]]);
        $r = new Reservation(
            venue:      $this->venue,
            guestName:  'Max',
            guestEmail: 'max@example.com',
            partySize:  2,
            startsAt:   (new \DateTimeImmutable('now'))->modify('+60 minutes'),   // nur noch 1 h → Frist (2 h) verpasst
            endsAt:     (new \DateTimeImmutable('now'))->modify('+3 hours'),
        );
        $r->confirm();

        try {
            $this->guestCancel($r);
            self::fail('Frist wurde nicht durchgesetzt.');
        } catch (\DomainException $e) {
            self::assertStringContainsString('2 Stunden', $e->getMessage());
        }
        self::assertSame('confirmed', $r->getStatus());
    }

    public function testCancellationInsideTheDeadlineIsAllowed(): void
    {
        $this->tenant->setUiSettings(['widgetFunctional' => ['onlineStornierung' => true, 'onlineStornierungMinuten' => 120]]);
        $r = new Reservation(
            venue:      $this->venue,
            guestName:  'Max',
            guestEmail: 'max@example.com',
            partySize:  2,
            startsAt:   (new \DateTimeImmutable('now'))->modify('+1 day'),
            endsAt:     (new \DateTimeImmutable('now'))->modify('+1 day +2 hours'),
        );
        $r->confirm();

        $this->guestCancel($r);

        self::assertSame('cancelled', $r->getStatus());
    }

    public function testDeadlineIsIgnoredWhenOnlineCancellationOptionIsOff(): void
    {
        // Bisheriges Verhalten: Storno über den Mail-Link bleibt möglich.
        $r = new Reservation(
            venue:      $this->venue,
            guestName:  'Max',
            guestEmail: 'max@example.com',
            partySize:  2,
            startsAt:   (new \DateTimeImmutable('now'))->modify('+10 minutes'),
            endsAt:     (new \DateTimeImmutable('now'))->modify('+2 hours'),
        );
        $r->confirm();

        $this->guestCancel($r);

        self::assertSame('cancelled', $r->getStatus());
    }
}
