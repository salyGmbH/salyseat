<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Menu;

use App\Module\Tenant\Application\Menu\MenuTextParser;
use PHPUnit\Framework\TestCase;

final class MenuTextParserTest extends TestCase
{
    public function testTypicalMenuWithSectionsPricesAndDescriptions(): void
    {
        $text = <<<TXT
        Trattoria Bella
        Tel. 0221 123456 · www.bella.de

        VORSPEISEN
        Bruschetta al Pomodoro .......... 7,90 €
        Geröstetes Brot mit Tomaten und Basilikum
        Carpaccio vom Rind (1,3,A) 12,50

        Hauptgerichte
        Wiener Schnitzel¹,³  18,90
        mit Kartoffelsalat
        Pasta Bolognese 13,90 / 15,90
        Steak 20 €

        GETRÄNKE
        Cola 0,3l 3,50
        Hauswein 0,2l 5,90

        DESSERTS
        Tiramisu
        6,50

        Alle Preise inkl. MwSt.
        1 = mit Farbstoff
        TXT;

        $s = MenuTextParser::parse($text);

        self::assertSame(['Vorspeisen', 'Hauptgerichte', 'Desserts'], array_column($s, 'title'), 'Getränke werden übersprungen');

        [$bruschetta, $carpaccio] = $s[0]['dishes'];
        self::assertSame('Bruschetta al Pomodoro', $bruschetta['name']);
        self::assertSame('7,90', $bruschetta['price']);
        self::assertSame('Geröstetes Brot mit Tomaten und Basilikum', $bruschetta['description']);
        self::assertSame('Carpaccio vom Rind', $carpaccio['name'], 'Zusatzstoff-Kennungen entfernt');

        $main = $s[1]['dishes'];
        self::assertSame(['Wiener Schnitzel', 'Pasta Bolognese', 'Steak'], array_column($main, 'name'));
        self::assertSame(['18,90', '15,90', '20'], array_column($main, 'price'), 'klein/groß → letzter Preis, "20 €" erkannt');
        self::assertSame('mit Kartoffelsalat', $main[0]['description']);

        self::assertSame('Tiramisu', $s[2]['dishes'][0]['name']);
        self::assertSame('6,50', $s[2]['dishes'][0]['price'], 'Preis in eigener Zeile wird zugeordnet');
    }

    public function testPriceBelowNameInsideSection(): void
    {
        // Rechtsbündige Preise landen beim Auslesen oft in einer eigenen Zeile.
        $s = MenuTextParser::parse("DESSERTS\nPanna Cotta\n5,90\nTiramisu\n6,50\nhausgemacht");

        self::assertSame(['Panna Cotta', 'Tiramisu'], array_column($s[0]['dishes'], 'name'));
        self::assertSame(['5,90', '6,50'], array_column($s[0]['dishes'], 'price'));
        self::assertSame('', $s[0]['dishes'][0]['description'], 'Name des nächsten Gerichts ist keine Beschreibung');
        self::assertSame('hausgemacht', $s[0]['dishes'][1]['description']);
    }

    public function testOcrQuirks(): void
    {
        // OCR: Umlaute fehlen, "0,3l" wird zu "0,31" — Getränke trotzdem raus, Größenangabe kein Preis.
        $s = MenuTextParser::parse("GETRANKE\nCola 0,31 3,50 €\nPIZZA\nMargherita 30cm 0,31 9,50");

        self::assertSame(['Pizza'], array_column($s, 'title'));
        self::assertSame('9,50', $s[0]['dishes'][0]['price']);
    }

    public function testWebsiteScreenshotLayoutWithPriceInDescription(): void
    {
        // Wie bei speis1.pdf (Webseiten-Screenshot): Name allein, Preis rechts neben
        // einer Beschreibungszeile; ein Name wurde von der OCR verschluckt.
        $text = "Speisekarte\nNr. Gericht Euro (€)\nPizza Bianca\nmit getrockneten Tomaten, Schafskäse, 21,00\npikanter Salami, Walnüssen & Rucola\n\n"
              . "Bunter Salat\nmit getrockneten Tomaten, karamellisierten\nZwiebeln, gebratenen Champignons, 18,90\nWalnüssen & Parmesan\n\n"
              . "mit getrockneten Tomaten, dazu 36,00\nRosmarinkartoffeln\n\n"
              . "Pistazien-Tiramisu 11,00\n\n\"1 koffeinhaltig, \"2 mit Farbstoff, \"3 mit Süßungsmittel";

        $dishes = MenuTextParser::parse($text)[0]['dishes'];

        self::assertSame(['Pizza Bianca', 'Bunter Salat', MenuTextParser::UNKNOWN_NAME, 'Pistazien-Tiramisu'], array_column($dishes, 'name'));
        self::assertSame(['21,00', '18,90', '36,00', '11,00'], array_column($dishes, 'price'));
        self::assertStringEndsWith('Walnüssen & Parmesan', $dishes[1]['description']);
        self::assertSame('mit getrockneten Tomaten, dazu Rosmarinkartoffeln', $dishes[2]['description']);
        self::assertSame('', $dishes[3]['description'], 'Zusatzstoff-Legende ist keine Beschreibung');
    }

    public function testOcrTextWithBlankLinesInsideDishBlocks(): void
    {
        // Echte Tesseract-Ausgabe von speis1.pdf (300 dpi): Leerzeilen mitten im Block,
        // die Namen "Kalbsfilet …" und "Paccheri …" wurden nicht erkannt.
        $text = "Pizza Bianca\nmit getrockneten Tomaten, Schafskäse, 21,00\npikanter Salami, Walnüssen & Rucola\n\n"
              . "Bunter Salat\n\nmit getrockneten Tomaten, karamellisierten\n\nZwiebein, gebratenen Champignons, 18,90\nWalnüssen & Parmesan\n\n"
              . "mit getrockneten Tomaten, dazu 36,00\nRosmarinkartoffeln\n\n"
              . "in feiner TomatenrahmsoBe mit\nRinderfiletspitzen, Walnüssen,\nBüffelmozzarella 8 getrockneten Tomaten\n\n23,50\n\n"
              . "Safranrisotto\n\nmit Erbsen, Krabben & Frühlingszwiebeln =\n\nPistazien-Tiramisu 11,00";

        $dishes = MenuTextParser::parse($text, ocr: true)[0]['dishes'];

        self::assertSame(
            ['Pizza Bianca', 'Bunter Salat', MenuTextParser::UNKNOWN_NAME, MenuTextParser::UNKNOWN_NAME, 'Safranrisotto', 'Pistazien-Tiramisu'],
            array_column($dishes, 'name'),
        );
        self::assertSame(['21,00', '18,90', '36,00', '23,50', '', '11,00'], array_column($dishes, 'price'));
    }

    public function testDishesWithoutSectionGoIntoDefaultSection(): void
    {
        $s = MenuTextParser::parse("Currywurst mit Pommes 8,50\nHalbes Hähnchen 11,-");

        self::assertSame('Speisen', $s[0]['title']);
        self::assertSame(['8,50', '11,00'], array_column($s[0]['dishes'], 'price'));
    }

    public function testNumbersWithoutCurrencyAreNotPrices(): void
    {
        // "Tisch 12" / "seit 1998" dürfen keine Gerichte werden.
        self::assertSame([], MenuTextParser::parse("Willkommen an Tisch 12\nFamilienbetrieb seit 1998"));
    }

    public function testEmptyOrNonMenuTextYieldsNothing(): void
    {
        self::assertSame([], MenuTextParser::parse(''));
        self::assertSame([], MenuTextParser::parse("Liebe Gäste,\nwir freuen uns auf euren Besuch."));
    }
}
