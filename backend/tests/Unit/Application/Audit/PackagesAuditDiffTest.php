<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Audit;

use App\Module\Tenant\Application\Audit\PackagesAuditDiff;
use PHPUnit\Framework\TestCase;

final class PackagesAuditDiffTest extends TestCase
{
    private function pkg(string $id, string $name, float $price = 39.0, bool $active = true): array
    {
        return ['id' => $id, 'name' => $name, 'pricePerPerson' => $price, 'active' => $active, 'includes' => ['Aperitif']];
    }

    public function testUnchangedListYieldsNoChanges(): void
    {
        $list = [$this->pkg('a', 'Menü A'), $this->pkg('b', 'Event B')];

        // Jede Einstellungsseite sendet die Packages aus dem Snapshot mit → kein Eintrag.
        self::assertSame([], PackagesAuditDiff::diff($list, $list));
    }

    public function testReorderingIsNotAChange(): void
    {
        $a = $this->pkg('a', 'Menü A');
        $b = $this->pkg('b', 'Event B');

        self::assertSame([], PackagesAuditDiff::diff([$a, $b], [$b, $a]));
    }

    public function testDetectsAddedRemovedAndChanged(): void
    {
        $before = [$this->pkg('a', 'Menü A', 39.0), $this->pkg('b', 'Event B')];
        $after  = [$this->pkg('a', 'Menü A', 45.0, false), $this->pkg('c', 'Feier C')];

        $changes = PackagesAuditDiff::diff($before, $after);

        self::assertSame(['Feier C'], $changes['packages_added']['to']);
        self::assertSame(['Event B'], $changes['packages_removed']['from']);
        self::assertSame(['Menü A: Preis 39,00 € → 45,00 €, Status aktiv → inaktiv'], $changes['packages_changed']['to']);
    }

    public function testFirstSaveFromEmpty(): void
    {
        $changes = PackagesAuditDiff::diff(null, [$this->pkg('a', 'Menü A')]);

        self::assertSame(['Menü A'], $changes['packages_added']['to']);
    }
}
