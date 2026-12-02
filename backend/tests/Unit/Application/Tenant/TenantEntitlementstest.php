<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Tenant;

use App\Module\Tenant\Application\TenantEntitlements;
use App\Module\Tenant\Domain\Entity\AddOn;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Tenant\Domain\Exception\FeatureNotIncludedException;
use App\Module\Tenant\Domain\Repository\AddOnRepositoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Spiegelt die Regeln aus admin/src/app/services/plan.service.ts (hasAddon / can).
 * Katalog wie in der Datenbank: packages+speisekarte ab Menü enthalten, schichtplan ab
 * Maître, vouchers/pms/whatsapp nur gebucht.
 */
final class TenantEntitlementsTest extends TestCase
{
    private function entitlements(): TenantEntitlements
    {
        $catalog = [
            'packages'    => 'menu',
            'speisekarte' => 'menu',
            'schichtplan' => 'maitre',
            'vouchers'    => null,
            'pms'         => null,
            'whatsapp'    => null,
        ];
        $addons = [];
        foreach ($catalog as $key => $includedFrom) {
            $a = $this->createStub(AddOn::class);
            $a->method('getKey')->willReturn($key);
            $a->method('getIncludedFromPlan')->willReturn($includedFrom);
            $addons[] = $a;
        }

        $repo = $this->createStub(AddOnRepositoryInterface::class);
        $repo->method('findAll')->willReturn($addons);

        return new TenantEntitlements($repo);
    }

    private function tenant(string $plan, array $booked = [], mixed $rawAddons = null): Tenant
    {
        $t = new Tenant('Restaurant', 'restaurant');
        $t->upgradePlan($plan);
        $t->setUiSettings(['addons' => $rawAddons ?? $booked]);

        return $t;
    }

    #[DataProvider('addonCases')]
    public function testAddon(string $plan, array $booked, string $addon, bool $expected): void
    {
        self::assertSame($expected, $this->entitlements()->hasAddon($this->tenant($plan, $booked), $addon));
    }

    /** @return iterable<string, array{0: string, 1: array<int, string>, 2: string, 3: bool}> */
    public static function addonCases(): iterable
    {
        yield 'gebucht: vouchers im Plan Tisch'       => ['tisch',  ['vouchers'], 'vouchers', true];
        yield 'nicht gebucht: vouchers'               => ['maitre', [],           'vouchers', false];
        yield 'nicht gebucht: pms selbst im Maître'   => ['maitre', [],           'pms',      false];
        yield 'nicht gebucht: whatsapp'               => ['menu',   ['pms'],      'whatsapp', false];
        yield 'packages ab Menü enthalten'            => ['menu',   [],           'packages', true];
        yield 'packages im Plan Tisch nicht'          => ['tisch',  [],           'packages', false];
        yield 'packages im Plan Tisch, aber gebucht'  => ['tisch',  ['packages'], 'packages', true];
        yield 'speisekarte ab Menü enthalten'         => ['menu',   [],           'speisekarte', true];
        yield 'speisekarte im Plan Tisch nicht'       => ['tisch',  [],           'speisekarte', false];
        yield 'schichtplan im Plan Menü nicht'        => ['menu',   [],           'schichtplan', false];
        yield 'schichtplan ab Maître enthalten'       => ['maitre', [],           'schichtplan', true];
        yield 'schichtplan im Menü, aber gebucht'     => ['menu',   ['schichtplan'], 'schichtplan', true];
        yield 'unbekanntes Add-on'                    => ['maitre', ['x'],        'gibt-es-nicht', false];
    }

    #[DataProvider('featureCases')]
    public function testPlanFeature(string $plan, string $feature, bool $expected): void
    {
        self::assertSame($expected, $this->entitlements()->hasFeature($this->tenant($plan), $feature));
    }

    /** @return iterable<string, array{0: string, 1: string, 2: bool}> */
    public static function featureCases(): iterable
    {
        yield 'Statistiken im Tisch'         => ['tisch',  'statistiken', false];
        yield 'Statistiken im Menü'          => ['menu',   'statistiken', true];
        yield 'Statistiken im Maître'        => ['maitre', 'statistiken', true];
        yield 'Notizen im Tisch'             => ['tisch',  'notizen',     false];
        yield 'Notizen im Menü'              => ['menu',   'notizen',     true];
        yield 'Bewertungen im Tisch'         => ['tisch',  'bewertungen', false];
        yield 'Bewertungen im Menü'          => ['menu',   'bewertungen', true];
        yield 'E-Mail-Design im Menü'        => ['menu',   'email-design', false];
        yield 'E-Mail-Design im Maître'      => ['maitre', 'email-design', true];
        yield 'unbekannte Funktion gesperrt' => ['maitre', 'gibt-es-nicht', false];
    }

    public function testUnknownPlanValueCountsAsLowest(): void
    {
        $t = $this->tenant('platin-deluxe');

        self::assertFalse($this->entitlements()->hasFeature($t, 'statistiken'));
        self::assertFalse($this->entitlements()->hasAddon($t, 'packages'));
    }

    public function testMalformedAddonSettingsDoNotCrashOrGrantAnything(): void
    {
        $t = $this->tenant('tisch', rawAddons: 'vouchers');   // String statt Liste

        self::assertFalse($this->entitlements()->hasAddon($t, 'vouchers'));
    }

    public function testAssertThrowsWithKindAndKey(): void
    {
        try {
            $this->entitlements()->assertAddon($this->tenant('maitre'), 'vouchers');
            self::fail('erwartet: FeatureNotIncludedException');
        } catch (FeatureNotIncludedException $e) {
            self::assertSame('addon', $e->kind);
            self::assertSame('vouchers', $e->key);
        }

        try {
            $this->entitlements()->assertFeature($this->tenant('tisch'), 'statistiken');
            self::fail('erwartet: FeatureNotIncludedException');
        } catch (FeatureNotIncludedException $e) {
            self::assertSame('plan', $e->kind);
            self::assertSame('statistiken', $e->key);
        }

        $this->entitlements()->assertAddon($this->tenant('maitre', ['vouchers']), 'vouchers');
        $this->entitlements()->assertFeature($this->tenant('menu'), 'statistiken');
        $this->addToAssertionCount(2);
    }
}
