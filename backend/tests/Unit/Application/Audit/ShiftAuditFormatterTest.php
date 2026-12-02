<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Audit;

use App\Module\Shift\Application\Audit\ShiftAuditFormatter;
use PHPUnit\Framework\TestCase;

final class ShiftAuditFormatterTest extends TestCase
{
    private ShiftAuditFormatter $fmt;

    protected function setUp(): void
    {
        $this->fmt = new ShiftAuditFormatter(
            ['emp-1' => 'Lena Vogel'],
            [['id' => 'us-1', 'name' => 'Bankett']],
        );
    }

    public function testBuiltInShiftWithTimes(): void
    {
        self::assertSame(
            'Lena Vogel · Fr 06.11. · Früh 07:00–15:00',
            $this->fmt->describeValues('emp-1', new \DateTimeImmutable('2026-11-06'), 'early', '07:00:00', '15:00:00', null),
        );
    }

    public function testUserShiftAbsenceAndUnknownEmployee(): void
    {
        self::assertSame(
            'Lena Vogel · Sa 07.11. · Bankett 18:00–23:00 · „Hochzeit"',
            $this->fmt->describeValues('emp-1', new \DateTimeImmutable('2026-11-07'), 'us-1', '18:00', '23:00', 'Hochzeit'),
        );
        self::assertSame(
            'Unbekannter Mitarbeiter · So 08.11. · Urlaub',
            $this->fmt->describeValues('gone', new \DateTimeImmutable('2026-11-08'), 'vacation', null, null, null),
        );
    }
}
