<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Audit;

use App\Module\Audit\Application\StaffIdCheckPolicy as P;
use PHPUnit\Framework\TestCase;

/** Muss dieselben Regeln haben wie staffIdActionEnabled() im Admin-Frontend. */
final class StaffIdCheckPolicyTest extends TestCase
{
    public function testNoConfigOrMasterOffMeansNothingIsLogged(): void
    {
        self::assertFalse(P::isEnabledIn(null, P::VOUCHER_CREATE));
        self::assertFalse(P::isEnabledIn(['enabled' => false, 'actions' => [P::VOUCHER_CREATE => true]], P::VOUCHER_CREATE));
    }

    public function testOnlyCheckedActionsAreEnabled(): void
    {
        $cfg = ['enabled' => true, 'actions' => [P::VOUCHER_CREATE => true, P::VOUCHER_DELETE => false]];

        self::assertTrue(P::isEnabledIn($cfg, P::VOUCHER_CREATE));
        self::assertFalse(P::isEnabledIn($cfg, P::VOUCHER_DELETE));
        self::assertFalse(P::isEnabledIn($cfg, P::PACKAGES_SAVE));
    }

    public function testLegacyConfigWithoutActionsCoversOriginalReservationActions(): void
    {
        $legacy = ['enabled' => true];

        self::assertTrue(P::isEnabledIn($legacy, P::RESERVATION_CANCEL));
        self::assertTrue(P::isEnabledIn($legacy, P::RESERVATION_EDIT));
        self::assertFalse(P::isEnabledIn($legacy, P::VOUCHER_CREATE));
    }
}
