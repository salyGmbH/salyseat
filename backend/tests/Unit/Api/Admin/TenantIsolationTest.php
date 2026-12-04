<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Admin;

use App\Api\Controller\Admin\ReservationPaymentController;
use App\Api\Controller\Admin\TableBlockController;
use App\Api\Controller\Admin\TenantSettingsController;
use App\Api\Controller\Admin\VenueBlockController;
use App\Module\Audit\Application\AuditActorResolver;
use App\Module\Audit\Application\AuditLogger;
use App\Module\Audit\Application\StaffIdCheckPolicy;
use App\Module\Audit\Domain\Repository\AuditLogRepositoryInterface;
use App\Module\Availability\Infrastructure\Persistence\DoctrineTableBlockRepository;
use App\Module\Availability\Infrastructure\Persistence\DoctrineVenueBlockRepository;
use App\Module\Payment\Domain\Gateway\PaymentGatewayInterface;
use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Staff\Application\Permission\StaffPermissionGuard;
use App\Module\Staff\Domain\Entity\Staff;
use App\Module\Staff\Infrastructure\Persistence\DoctrineStaffRepository;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Tenant\Infrastructure\Persistence\DoctrineTenantRepository;
use App\Module\User\Domain\Entity\User;
use App\Module\Venue\Domain\Entity\Venue;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;

/**
 * Regressionstests für die Mandantentrennung in Admin-Endpunkten, die früher
 * Objekte nur per ID geladen haben (ohne Tenant-Prüfung), und für den Schutz
 * serverseitig verwalteter Tenant-Einstellungen.
 */
final class TenantIsolationTest extends TestCase
{
    private Tenant $tenantA;
    private Tenant $tenantB;
    private User $adminA;
    private Venue $venueA;
    private Venue $venueB;

    protected function setUp(): void
    {
        $this->tenantA = new Tenant('Restaurant A', 'restaurant-a');
        $this->tenantB = new Tenant('Restaurant B', 'restaurant-b');

        $this->adminA = new User('admin-a@example.com');
        $this->adminA->setTenant($this->tenantA);

        $this->venueA = new Venue($this->tenantA, 'Saal A', 'restaurant');
        $this->venueB = new Venue($this->tenantB, 'Saal B', 'restaurant');
    }

    /**
     * Audit-Abhängigkeiten der Controller: echte (finale) Klassen mit Stub-Repositories —
     * für die Mandantentrennung ist nur relevant, dass sie nicht stören.
     */
    private function actorResolver(): AuditActorResolver
    {
        return new AuditActorResolver($this->createStub(DoctrineStaffRepository::class));
    }

    private function auditLogger(): AuditLogger
    {
        return new AuditLogger($this->createStub(AuditLogRepositoryInterface::class), new NullLogger(), new StaffIdCheckPolicy());
    }

    private function reservationIn(Venue $venue): Reservation
    {
        $r = new Reservation(
            venue:      $venue,
            guestName:  'Max Mustermann',
            guestEmail: 'max@example.com',
            partySize:  2,
            startsAt:   new \DateTimeImmutable('2026-12-05 19:00:00'),
            endsAt:     new \DateTimeImmutable('2026-12-05 21:00:00'),
        );
        $r->setPaymentIntent('pi_test_123', 'manual');
        $r->markPaymentAuthorized(); // setPaymentIntent() setzt nur 'pending'; 'authorized' kommt vom Stripe-Webhook

        return $r;
    }

    /** @param object|null $entity Ergebnis von find() */
    private function emReturning(?object $entity): EntityManagerInterface
    {
        $repo = $this->createStub(EntityRepository::class);
        $repo->method('find')->willReturn($entity);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);

        return $em;
    }

    private function withContainer(object $controller): object
    {
        $controller->setContainer(new Container());

        return $controller;
    }

    // ── Zahlungen ────────────────────────────────────────────────────────────

    public function testCannotCaptureForeignTenantsPayment(): void
    {
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::never())->method('capturePayment');

        $controller = $this->withContainer(new ReservationPaymentController(
            $gateway,
            $this->emReturning($this->reservationIn($this->venueB)),
            $this->actorResolver(),
            $this->auditLogger(),
        ));

        $response = $controller->capture('0190f0a0-0000-7000-8000-000000000001', new Request(), $this->adminA);

        self::assertSame(404, $response->getStatusCode());
    }

    public function testCannotReleaseForeignTenantsPayment(): void
    {
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::never())->method('releasePayment');

        $controller = $this->withContainer(new ReservationPaymentController(
            $gateway,
            $this->emReturning($this->reservationIn($this->venueB)),
            $this->actorResolver(),
            $this->auditLogger(),
        ));

        $response = $controller->release('0190f0a0-0000-7000-8000-000000000001', new Request(), $this->adminA);

        self::assertSame(404, $response->getStatusCode());
    }

    public function testCanCaptureOwnTenantsPayment(): void
    {
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::once())->method('capturePayment')->with('pi_test_123');

        $em = $this->emReturning($this->reservationIn($this->venueA));
        $controller = $this->withContainer(new ReservationPaymentController($gateway, $em, $this->actorResolver(), $this->auditLogger()));

        $response = $controller->capture('0190f0a0-0000-7000-8000-000000000001', new Request(), $this->adminA);

        self::assertSame(200, $response->getStatusCode());
    }

    public function testUserWithoutTenantCannotCapture(): void
    {
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::never())->method('capturePayment');

        $controller = $this->withContainer(new ReservationPaymentController(
            $gateway,
            $this->emReturning($this->reservationIn($this->venueA)),
            $this->actorResolver(),
            $this->auditLogger(),
        ));

        $platformAdmin = new User('platform@example.com', ['ROLE_PLATFORM_ADMIN']);
        $response = $controller->capture('0190f0a0-0000-7000-8000-000000000001', new Request(), $platformAdmin);

        self::assertSame(404, $response->getStatusCode());
    }

    // ── Raum-/Tischsperren ───────────────────────────────────────────────────

    public function testCannotListOrCreateOrDeleteForeignVenueBlocks(): void
    {
        $repo = $this->createMock(DoctrineVenueBlockRepository::class);
        $repo->expects(self::never())->method('findByVenue');
        $repo->expects(self::never())->method('save');
        $repo->expects(self::never())->method('delete');

        $controller = $this->withContainer(new VenueBlockController(
            $this->emReturning($this->venueB),
            $repo,
            $this->createStub(Connection::class),
        ));

        $id = '0190f0a0-0000-7000-8000-000000000002';
        self::assertSame(404, $controller->list($id, $this->adminA)->getStatusCode());
        self::assertSame(404, $controller->create($id, new Request(content: '{}'), $this->adminA)->getStatusCode());
        self::assertSame(404, $controller->delete($id, $id, $this->adminA)->getStatusCode());
    }

    public function testCannotListOrCreateOrDeleteForeignTableBlocks(): void
    {
        $repo = $this->createMock(DoctrineTableBlockRepository::class);
        $repo->expects(self::never())->method('findByVenue');
        $repo->expects(self::never())->method('save');
        $repo->expects(self::never())->method('delete');

        $controller = $this->withContainer(new TableBlockController(
            $this->emReturning($this->venueB),
            $repo,
            $this->createStub(Connection::class),
        ));

        $id = '0190f0a0-0000-7000-8000-000000000002';
        self::assertSame(404, $controller->list($id, $this->adminA)->getStatusCode());
        self::assertSame(404, $controller->create($id, new Request(content: '{}'), $this->adminA)->getStatusCode());
        self::assertSame(404, $controller->delete($id, $id, $this->adminA)->getStatusCode());
    }

    public function testCanListOwnVenueBlocks(): void
    {
        $repo = $this->createMock(DoctrineVenueBlockRepository::class);
        $repo->expects(self::once())->method('findByVenue')->willReturn([]);

        $controller = $this->withContainer(new VenueBlockController(
            $this->emReturning($this->venueA),
            $repo,
            $this->createStub(Connection::class),
        ));

        self::assertSame(200, $controller->list('0190f0a0-0000-7000-8000-000000000002', $this->adminA)->getStatusCode());
    }

    // ── Tenant-Einstellungen ─────────────────────────────────────────────────

    /** Settings-Controller mit Mitarbeiterin Nr. 7 in der angegebenen Rolle. */
    private function settingsController(string $role): TenantSettingsController
    {
        $staff = new Staff($this->tenantA, 7, 'Mia', null, $role);
        $staffRepo = $this->createStub(DoctrineStaffRepository::class);
        $staffRepo->method('findActiveByTenantAndNumber')->willReturnCallback(fn (Tenant $t, int $n) => $n === 7 ? $staff : null);

        return $this->withContainer(new TenantSettingsController(
            $this->createStub(DoctrineTenantRepository::class),
            new StaffPermissionGuard($staffRepo),
            $this->actorResolver(),
            $this->auditLogger(),
        ));
    }

    public function testTenantCannotActivateAddonsViaSettingsPut(): void
    {
        $this->tenantA->setUiSettings(['addons' => ['reviews'], 'widgetDesign' => ['layout' => 'card']]);

        $this->settingsController('admin')->put($this->adminA, new Request(content: json_encode([
            'addons'       => ['reviews', 'whatsapp', 'pms'],   // Selbstbedienung → muss ignoriert werden
            '_publicKey'   => 'fremder-key',
            'widgetDesign' => ['layout' => 'sidebar'],           // legitime Änderung
            'actingEmployeeNumber' => 7,
        ], JSON_THROW_ON_ERROR)));

        $saved = $this->tenantA->getUiSettings();
        self::assertSame(['reviews'], $saved['addons']);
        self::assertArrayNotHasKey('_publicKey', $saved);
        self::assertSame(['layout' => 'sidebar'], $saved['widgetDesign']);
    }

    public function testSettingsChangeWithoutStaffIdIsRejected(): void
    {
        $this->tenantA->setUiSettings(['widgetDesign' => ['layout' => 'card']]);

        $response = $this->settingsController('admin')->put($this->adminA, new Request(content: json_encode([
            'widgetDesign' => ['layout' => 'sidebar'],
        ], JSON_THROW_ON_ERROR)));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(['layout' => 'card'], $this->tenantA->getUiSettings()['widgetDesign']);
    }

    public function testStaffMayNotChangeSettingsButUnchangedSnapshotPasses(): void
    {
        $this->tenantA->setUiSettings(['widgetDesign' => ['layout' => 'card'], 'reservationTiming' => ['defaultDurationMinutes' => 120]]);
        $controller = $this->settingsController('staff');

        $denied = $controller->put($this->adminA, new Request(content: json_encode([
            'widgetDesign' => ['layout' => 'card'],
            'reservationTiming' => ['defaultDurationMinutes' => 90],
            'actingEmployeeNumber' => 7,
        ], JSON_THROW_ON_ERROR)));
        self::assertSame(403, $denied->getStatusCode());
        self::assertSame(['defaultDurationMinutes' => 120], $this->tenantA->getUiSettings()['reservationTiming']);

        // Nichts geändert → keine Rechte nötig (z. B. doppeltes Speichern)
        $same = $controller->put($this->adminA, new Request(content: json_encode([
            'widgetDesign' => ['layout' => 'card'],
        ], JSON_THROW_ON_ERROR)));
        self::assertSame(200, $same->getStatusCode());
    }

    public function testManagerMayChangeOperationsButNotAccount(): void
    {
        $this->tenantA->setUiSettings(['reservationTiming' => ['defaultDurationMinutes' => 120]]);
        $controller = $this->settingsController('manager');

        $ok = $controller->put($this->adminA, new Request(['acting_staff' => '7'], content: json_encode([
            'reservationTiming' => ['defaultDurationMinutes' => 90],
        ], JSON_THROW_ON_ERROR)));
        self::assertSame(200, $ok->getStatusCode());

        $denied = $controller->put($this->adminA, new Request(['acting_staff' => '7'], content: json_encode([
            'sessionTtlSeconds' => 60,
        ], JSON_THROW_ON_ERROR)));
        self::assertSame(403, $denied->getStatusCode());
        self::assertStringContainsString('Konto & Integrationen', json_decode($denied->getContent(), true)['error']);
    }
}
