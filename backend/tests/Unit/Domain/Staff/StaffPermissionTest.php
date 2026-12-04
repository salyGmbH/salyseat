<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Staff;

use App\Module\Staff\Domain\Permission\SettingsArea;
use App\Module\Staff\Domain\Permission\StaffPermission;
use PHPUnit\Framework\TestCase;

final class StaffPermissionTest extends TestCase
{
    public function testAdminMayAlwaysEvenIfMatrixSaysNo(): void
    {
        $matrix = ['admin' => [StaffPermission::EINSTELLUNGEN_KONTO => false]];

        self::assertTrue(StaffPermission::allows($matrix, 'admin', StaffPermission::EINSTELLUNGEN_KONTO));
    }

    public function testDefaultsMatchTheMatrixShownInTheFrontend(): void
    {
        self::assertTrue(StaffPermission::allows([], 'manager', StaffPermission::SCHICHTPLAN_VEROEFFENTLICHEN));
        self::assertTrue(StaffPermission::allows([], 'manager', StaffPermission::EINSTELLUNGEN_BETRIEB));
        self::assertTrue(StaffPermission::allows([], 'manager', StaffPermission::ZEITERFASSUNG_ALLE));
        self::assertFalse(StaffPermission::allows([], 'manager', StaffPermission::EINSTELLUNGEN_KONTO));

        self::assertFalse(StaffPermission::allows([], 'staff', StaffPermission::SCHICHTPLAN_BEARBEITEN));
        self::assertFalse(StaffPermission::allows([], 'staff', StaffPermission::SCHICHTPLAN_VEROEFFENTLICHEN));
        self::assertFalse(StaffPermission::allows([], 'staff', StaffPermission::EINSTELLUNGEN_GAESTE));
    }

    public function testStoredValueOverridesDefault(): void
    {
        $matrix = [
            'manager' => [StaffPermission::SCHICHTPLAN_VEROEFFENTLICHEN => false],
            'staff'   => [StaffPermission::SCHICHTPLAN_BEARBEITEN => true],
        ];

        self::assertFalse(StaffPermission::allows($matrix, 'manager', StaffPermission::SCHICHTPLAN_VEROEFFENTLICHEN));
        self::assertTrue(StaffPermission::allows($matrix, 'staff', StaffPermission::SCHICHTPLAN_BEARBEITEN));
        // andere Rechte der Rolle bleiben beim Default
        self::assertTrue(StaffPermission::allows($matrix, 'manager', StaffPermission::SCHICHTPLAN_BEARBEITEN));
    }

    public function testUnknownRoleOrPermissionOrBrokenMatrixDenies(): void
    {
        self::assertFalse(StaffPermission::allows([], 'praktikant', StaffPermission::EINSTELLUNGEN_BETRIEB));
        self::assertFalse(StaffPermission::allows([], 'manager', 'gibt.es.nicht'));
        self::assertFalse(StaffPermission::allows('kaputt', 'staff', StaffPermission::SCHICHTPLAN_BEARBEITEN));
        self::assertTrue(StaffPermission::allows(['manager' => 'kaputt'], 'manager', StaffPermission::SCHICHTPLAN_BEARBEITEN));
    }

    public function testSettingsKeysMapToAreas(): void
    {
        self::assertSame(StaffPermission::EINSTELLUNGEN_BETRIEB, SettingsArea::requiredFor('reservationTiming'));
        self::assertSame(StaffPermission::EINSTELLUNGEN_GAESTE, SettingsArea::requiredFor('widgetDesign'));
        self::assertSame(StaffPermission::EINSTELLUNGEN_KONTO, SettingsArea::requiredFor('bankDetails'));
        self::assertSame(SettingsArea::ADMIN_ONLY, SettingsArea::requiredFor('permissions'));
        self::assertSame(SettingsArea::ADMIN_ONLY, SettingsArea::requiredFor('staffIdCheck'));
        // Unbekannt → strengste freigebbare Stufe
        self::assertSame(StaffPermission::EINSTELLUNGEN_KONTO, SettingsArea::requiredFor('neuerSchluessel'));
    }

    public function testOnlyChangedKeysRequireAPermission(): void
    {
        $existing = [
            'reservationTiming' => ['defaultDurationMinutes' => 120],
            'widgetDesign'      => ['primary' => '#000', 'radius' => 8],
            'permissions'       => ['manager' => ['x' => true]],
        ];
        // Seite "Reservierungen" schickt den ganzen Snapshot, ändert nur reservationTiming
        $incoming = [...$existing, 'reservationTiming' => ['defaultDurationMinutes' => 90]];

        self::assertSame([StaffPermission::EINSTELLUNGEN_BETRIEB], SettingsArea::requiredForChanges($incoming, $existing));
    }

    public function testUnchangedSnapshotNeedsNothingEvenWithOtherKeyOrder(): void
    {
        $existing = ['widgetDesign' => ['primary' => '#000', 'radius' => 8], 'packages' => [['id' => 1, 'name' => 'A']]];
        $incoming = ['widgetDesign' => ['radius' => 8, 'primary' => '#000'], 'packages' => [['name' => 'A', 'id' => 1]]];

        self::assertSame([], SettingsArea::requiredForChanges($incoming, $existing));
    }

    public function testListOrderStillCounts(): void
    {
        $existing = ['statuses' => [['key' => 'a'], ['key' => 'b']]];
        $incoming = ['statuses' => [['key' => 'b'], ['key' => 'a']]];

        self::assertSame([StaffPermission::EINSTELLUNGEN_BETRIEB], SettingsArea::requiredForChanges($incoming, $existing));
    }

    public function testNewKeyAndSeveralAreasAreCollectedOnce(): void
    {
        $incoming = ['themeMode' => 'dark', 'stripeSettings' => ['x' => 1], 'emailSettings' => ['a' => 1], 'permissions' => ['staff' => []]];

        self::assertEqualsCanonicalizing(
            [StaffPermission::EINSTELLUNGEN_KONTO, StaffPermission::EINSTELLUNGEN_GAESTE, SettingsArea::ADMIN_ONLY],
            SettingsArea::requiredForChanges($incoming, []),
        );
    }
}
