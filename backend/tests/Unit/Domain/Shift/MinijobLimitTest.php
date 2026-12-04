<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Shift;

use App\Module\Shift\Domain\Compliance\MinijobLimit;
use PHPUnit\Framework\TestCase;

/** Grenze = Mindestlohn × 130 / 3, auf volle Euro aufgerundet (§8 Abs. 1a SGB IV). */
final class MinijobLimitTest extends TestCase
{
    public function testBekannteGrenzenWerdenAusDemMindestlohnBerechnet(): void
    {
        $this->assertSame(53800, MinijobLimit::monthlyLimitCents(2024));
        $this->assertSame(55600, MinijobLimit::monthlyLimitCents(2025));
        $this->assertSame(60300, MinijobLimit::monthlyLimitCents(2026));
        $this->assertSame(63300, MinijobLimit::monthlyLimitCents(2027));
    }

    public function testSpaetereJahreBehaltenDenLetztenBekanntenWert(): void
    {
        $this->assertSame(1460, MinijobLimit::minimumWageCents(2030));
        $this->assertSame(1241, MinijobLimit::minimumWageCents(2020));
    }
}
