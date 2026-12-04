<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Security;

use App\Api\Controller\Admin\CalendarFeedController;
use App\Api\Controller\Admin\OpeningHoursController;
use App\Api\Controller\Admin\ShiftPlanController;
use App\Api\Controller\Admin\TourController;
use App\Api\Security\Attribute\RequiresStaffPermission;
use App\Api\Security\StaffPermissionSubscriber;
use App\Module\Staff\Application\Permission\StaffPermissionGuard;
use App\Module\Staff\Domain\Entity\Staff;
use App\Module\Staff\Domain\Permission\SettingsArea;
use App\Module\Staff\Domain\Permission\StaffPermission;
use App\Module\Staff\Infrastructure\Persistence\DoctrineStaffRepository;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class FakeShiftController
{
    #[RequiresStaffPermission(StaffPermission::SCHICHTPLAN_VEROEFFENTLICHEN)]
    public function publish(): JsonResponse { return new JsonResponse(['ok' => true]); }

    public function open(): JsonResponse { return new JsonResponse(['ok' => true]); }

    #[RequiresStaffPermission(StaffPermission::EINSTELLUNGEN_BETRIEB)]
    public function saveSettings(): JsonResponse { return new JsonResponse(['ok' => true]); }

    #[RequiresStaffPermission(SettingsArea::ADMIN_ONLY)]
    public function adminOnly(): JsonResponse { return new JsonResponse(['ok' => true]); }
}

final class StaffPermissionSubscriberTest extends TestCase
{
    private Tenant $tenant;

    protected function setUp(): void
    {
        $this->tenant = new Tenant('Restaurant', 'restaurant');
    }

    /** Mitarbeiter: 1 = Admin, 2 = Lena (Staff), 3 = Manager */
    private function subscriber(): StaffPermissionSubscriber
    {
        $people = [
            1 => new Staff($this->tenant, 1, 'Chefin', null, 'admin'),
            2 => new Staff($this->tenant, 2, 'Lena Vogel', null, 'staff'),
            3 => new Staff($this->tenant, 3, 'Max', null, 'manager'),
        ];
        $repo = $this->createStub(DoctrineStaffRepository::class);
        $repo->method('findActiveByTenantAndNumber')->willReturnCallback(fn (Tenant $t, int $n) => $people[$n] ?? null);

        $user = new User('chef@example.com');
        $user->setTenant($this->tenant);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return new StaffPermissionSubscriber($security, new StaffPermissionGuard($repo));
    }

    /** @return array{status: int, json: array<string, mixed>}|null null = durchgelassen */
    private function call(string $method, Request $request): ?array
    {
        $event = new ControllerEvent($this->createStub(HttpKernelInterface::class), [new FakeShiftController(), $method], $request, HttpKernelInterface::MAIN_REQUEST);
        $original = $event->getController();
        $this->subscriber()->onController($event);
        if ($event->getController() === $original) {
            return null;
        }
        $response = ($event->getController())();

        return ['status' => $response->getStatusCode(), 'json' => json_decode($response->getContent(), true)];
    }

    private static function withQuery(int $number): Request
    {
        return new Request(['acting_staff' => (string) $number]);
    }

    public function testWithoutStaffNumberIsRejected(): void
    {
        $r = $this->call('publish', new Request());

        self::assertSame(403, $r['status']);
        self::assertSame('permission_denied', $r['json']['code']);
        self::assertStringContainsString('Mitarbeiter-ID', $r['json']['error']);
    }

    public function testUnknownNumberIsRejected(): void
    {
        self::assertSame(403, $this->call('publish', self::withQuery(99))['status']);
    }

    public function testStaffMayNotPublishByDefault(): void
    {
        $r = $this->call('publish', self::withQuery(2));

        self::assertSame(403, $r['status']);
        self::assertStringContainsString('Schichtplan veröffentlichen', $r['json']['error']);
    }

    public function testManagerAndAdminMayPublish(): void
    {
        self::assertNull($this->call('publish', self::withQuery(3)));
        self::assertNull($this->call('publish', self::withQuery(1)));
    }

    public function testMatrixCanGrantStaffAndRevokeManager(): void
    {
        $this->tenant->setUiSettings(['permissions' => [
            'staff'   => [StaffPermission::SCHICHTPLAN_VEROEFFENTLICHEN => true],
            'manager' => [StaffPermission::SCHICHTPLAN_VEROEFFENTLICHEN => false],
        ]]);

        self::assertNull($this->call('publish', self::withQuery(2)));
        self::assertSame(403, $this->call('publish', self::withQuery(3))['status']);
    }

    public function testNumberFromBodyOfStaffIdPromptIsAccepted(): void
    {
        $request = new Request([], [], [], [], [], [], json_encode(['performed_by_employee_number' => 3]));

        self::assertNull($this->call('publish', $request));
    }

    public function testExplicitlyConfirmedNumberBeatsSessionNumber(): void
    {
        // Angemeldet als Lena (Staff), für diese Aktion als Admin bestätigt
        $request = new Request(['acting_staff' => '2'], [], [], [], [], [], json_encode(['actingEmployeeNumber' => 1]));

        self::assertNull($this->call('publish', $request));
    }

    // ── Schalter "Mitarbeiter-ID beim Öffnen der Einstellungen" ──────────────

    public function testSettingsNeedStaffNumberByDefault(): void
    {
        // Kein staffIdCheck.settings gespeichert → bisheriges Verhalten
        self::assertSame(403, $this->call('saveSettings', new Request())['status']);

        $this->tenant->setUiSettings(['staffIdCheck' => ['enabled' => true]]);
        self::assertSame(403, $this->call('saveSettings', new Request())['status']);
    }

    public function testSettingsWithoutStaffNumberWhenSwitchedOff(): void
    {
        $this->tenant->setUiSettings(['staffIdCheck' => ['enabled' => false, 'settings' => false]]);

        self::assertNull($this->call('saveSettings', new Request()));
        // Auch Staff ohne Matrix-Recht — die Matrix gilt für den Bereich dann nicht
        self::assertNull($this->call('saveSettings', self::withQuery(2)));
    }

    public function testAdminOnlyAndShiftPlanStayProtectedWhenSwitchedOff(): void
    {
        $this->tenant->setUiSettings(['staffIdCheck' => ['enabled' => false, 'settings' => false]]);

        // Sonst könnte jeder mit dem Login den Schalter zurückdrehen / sich Rechte geben
        self::assertSame(403, $this->call('adminOnly', new Request())['status']);
        self::assertSame(403, $this->call('adminOnly', self::withQuery(3))['status']);
        self::assertNull($this->call('adminOnly', self::withQuery(1)));

        // Schichtplan ist kein Einstellungs-Bereich → unverändert geschützt
        self::assertSame(403, $this->call('publish', new Request())['status']);
    }

    public function testOnlyExplicitFalseSwitchesOff(): void
    {
        // "0", null o. Ä. aus einem kaputten Snapshot dürfen den Schutz nicht still abschalten
        foreach ([null, 0, '0', ''] as $value) {
            $this->tenant->setUiSettings(['staffIdCheck' => ['enabled' => true, 'settings' => $value]]);
            self::assertSame(403, $this->call('saveSettings', new Request())['status'], var_export($value, true));
        }
    }

    public function testRoutesWithoutAttributeStayOpen(): void
    {
        self::assertNull($this->call('open', new Request()));
    }

    /**
     * Schutz gegen Vergessen: die schreibenden Schichtplan-/Einstellungs-Routen
     * tragen das Attribut — Stempeln (Zeiterfassung) bewusst nicht.
     */
    public function testProtectedRoutesCarryTheAttribute(): void
    {
        $expect = [
            [ShiftPlanController::class, 'publish',          StaffPermission::SCHICHTPLAN_VEROEFFENTLICHEN],
            [ShiftPlanController::class, 'sendPdf',          StaffPermission::SCHICHTPLAN_VEROEFFENTLICHEN],
            [ShiftPlanController::class, 'upsertShift',      StaffPermission::SCHICHTPLAN_BEARBEITEN],
            [ShiftPlanController::class, 'moveShift',        StaffPermission::SCHICHTPLAN_BEARBEITEN],
            [ShiftPlanController::class, 'deleteShift',      StaffPermission::SCHICHTPLAN_BEARBEITEN],
            [ShiftPlanController::class, 'saveSettings',     StaffPermission::SCHICHTPLAN_BEARBEITEN],
            [ShiftPlanController::class, 'updateSwap',       StaffPermission::SCHICHTPLAN_BEARBEITEN],
            [OpeningHoursController::class, 'putHours',      StaffPermission::EINSTELLUNGEN_BETRIEB],
            [TourController::class, 'create',                StaffPermission::EINSTELLUNGEN_GAESTE],
            [CalendarFeedController::class, 'regenerate',    StaffPermission::EINSTELLUNGEN_KONTO],
        ];
        foreach ($expect as [$class, $method, $permission]) {
            $attrs = (new \ReflectionMethod($class, $method))->getAttributes(RequiresStaffPermission::class);
            self::assertCount(1, $attrs, "$class::$method");
            self::assertSame($permission, $attrs[0]->newInstance()->permission, "$class::$method");
        }

        foreach (['checkIn', 'checkOut', 'pauseStart', 'pauseEnd', 'createSwap'] as $open) {
            self::assertSame([], (new \ReflectionMethod(ShiftPlanController::class, $open))->getAttributes(RequiresStaffPermission::class), $open);
        }
    }
}
