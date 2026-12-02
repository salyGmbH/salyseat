<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain;

use App\Module\Reservation\Domain\Service\PreorderSelection;
use PHPUnit\Framework\TestCase;

final class PreorderSelectionTest extends TestCase
{
    private const MENU = [
        ['id' => 's1', 'title' => 'Hauptgerichte', 'gerichte' => [
            ['id' => 'd1', 'name' => 'Wiener Schnitzel', 'price' => '18,90'],
            ['id' => 'd2', 'name' => 'Risotto',          'price' => ''],
        ]],
    ];

    public function testSnapshotsNamePriceAndMergesDuplicates(): void
    {
        $items = PreorderSelection::normalize(
            [['dish_id' => 'd1', 'quantity' => 2], ['dish_id' => 'd1', 'quantity' => 1], ['dish_id' => 'd2', 'quantity' => 1]],
            self::MENU,
            4,
        );

        self::assertSame([
            ['dish_id' => 'd1', 'dish_name' => 'Wiener Schnitzel', 'section_title' => 'Hauptgerichte', 'price' => '18,90', 'quantity' => 3],
            ['dish_id' => 'd2', 'dish_name' => 'Risotto',          'section_title' => 'Hauptgerichte', 'price' => null,    'quantity' => 1],
        ], $items);
    }

    public function testUnknownDishIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        PreorderSelection::normalize([['dish_id' => 'gibts-nicht', 'quantity' => 1]], self::MENU, 2);
    }

    public function testClientCannotSmuggleNameOrPrice(): void
    {
        $items = PreorderSelection::normalize([['dish_id' => 'd1', 'quantity' => 1, 'dish_name' => 'Gratis', 'price' => '0']], self::MENU, 1);

        self::assertSame('Wiener Schnitzel', $items[0]['dish_name']);
        self::assertSame('18,90', $items[0]['price']);
    }

    public function testInvalidQuantitiesAreRejected(): void
    {
        foreach ([0, -1, '2', 1.5] as $q) {
            try {
                PreorderSelection::normalize([['dish_id' => 'd1', 'quantity' => $q]], self::MENU, 2);
                self::fail('Menge ' . var_export($q, true) . ' wurde akzeptiert.');
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testLimitsAgainstSpam(): void
    {
        // Pro Gericht max. 20 …
        try {
            PreorderSelection::normalize([['dish_id' => 'd1', 'quantity' => 21]], self::MENU, 10);
            self::fail('21 pro Gericht wurde akzeptiert.');
        } catch (\DomainException) {
            $this->addToAssertionCount(1);
        }

        // … und insgesamt max. 4 pro Person (2 Personen → 8).
        self::assertCount(1, PreorderSelection::normalize([['dish_id' => 'd1', 'quantity' => 8]], self::MENU, 2));
        $this->expectException(\DomainException::class);
        PreorderSelection::normalize([['dish_id' => 'd1', 'quantity' => 5], ['dish_id' => 'd2', 'quantity' => 4]], self::MENU, 2);
    }
}
