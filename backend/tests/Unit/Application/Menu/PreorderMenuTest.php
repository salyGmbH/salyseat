<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Menu;

use App\Module\Tenant\Application\Menu\PreorderMenuSanitizer;
use App\Module\Tenant\Application\Menu\PreorderMenuSource;
use PHPUnit\Framework\TestCase;

final class PreorderMenuTest extends TestCase
{
    public function testImportShapeIsNormalizedToEditorShape(): void
    {
        $result = PreorderMenuSanitizer::normalize([
            ['title' => '  Vorspeisen ', 'dishes' => [
                ['name' => 'Bruschetta', 'description' => "Brot\n mit Tomate", 'price' => '7,90', 'allergene' => ['gluten', 'erfunden', 'gluten']],
                ['name' => '   ', 'description' => 'ohne Namen', 'price' => '1'],
            ]],
            ['title' => 'Leer', 'dishes' => []],
        ], ['gluten']);

        self::assertCount(1, $result, 'Leere Rubrik fällt weg');
        self::assertSame('Vorspeisen', $result[0]['title']);
        self::assertCount(1, $result[0]['gerichte'], 'Gericht ohne Namen fällt weg');
        $dish = $result[0]['gerichte'][0];
        self::assertSame('Brot mit Tomate', $dish['description']);
        self::assertSame(['gluten'], $dish['allergene'], 'Nur bekannte Allergene, ohne Duplikate');
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $dish['id'], 'Neue Einträge bekommen eine ID');
    }

    public function testExistingIdsAreKeptForStableKitchenTotals(): void
    {
        $result = PreorderMenuSanitizer::normalize(
            [['id' => 's1', 'title' => 'Haupt', 'gerichte' => [['id' => 'dish-42', 'name' => 'Steak', 'price' => '20']]]],
            [],
        );

        self::assertSame('s1', $result[0]['id']);
        self::assertSame('dish-42', $result[0]['gerichte'][0]['id']);
    }

    public function testInvalidIdsAndOverlongTextAreReplacedOrCut(): void
    {
        $result = PreorderMenuSanitizer::normalize(
            [['title' => 'X', 'gerichte' => [['id' => '<script>', 'name' => str_repeat('a', 500)]]]],
            [],
        );

        self::assertNotSame('<script>', $result[0]['gerichte'][0]['id']);
        self::assertSame(120, mb_strlen($result[0]['gerichte'][0]['name']));
    }

    public function testSourceSelection(): void
    {
        $ui = [
            'speisekarteKonfiguration' => ['sections' => [['title' => 'Editor']]],
            'essenswuenscheKarte'      => ['sections' => [['title' => 'Liste']]],
        ];

        self::assertSame('Editor', PreorderMenuSource::sections($ui)[0]['title'], 'Default bleibt der Editor');

        $ui['widgetFunctional']['essenswuenscheQuelle'] = 'eigene_liste';
        self::assertSame('Liste', PreorderMenuSource::sections($ui)[0]['title']);

        $ui['widgetFunctional']['essenswuenscheQuelle'] = 'quatsch';
        self::assertSame('Editor', PreorderMenuSource::sections($ui)[0]['title']);
    }
}
