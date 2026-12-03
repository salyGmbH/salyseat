<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Announcement;

use App\Module\Announcement\Domain\Entity\Announcement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AnnouncementTest extends TestCase
{
    public function testNewAnnouncementIsDraftUntilPublished(): void
    {
        $a = new Announcement('Essenswünsche', "Gäste können jetzt\nGerichte vormerken.", 'feature');

        self::assertFalse($a->isPublished());
        $a->publish();
        self::assertTrue($a->isPublished());
        self::assertSame("Gäste können jetzt\nGerichte vormerken.", $a->getBody());
    }

    public function testRepublishKeepsOriginalDate(): void
    {
        $a = new Announcement('Titel', 'Text', 'info');
        $a->publish();
        $first = $a->getPublishedAt();

        // Erneutes Veröffentlichen (z. B. nach Bearbeiten) rückt den Eintrag nicht nach oben.
        $a->publish();
        self::assertSame($first, $a->getPublishedAt());

        $a->unpublish();
        self::assertFalse($a->isPublished());
    }

    public function testImagesOnlyOwnUploadsAndMaxFour(): void
    {
        $a = new Announcement('Titel', 'Text', 'feature');
        $ok = '/uploads/announcements/' . str_repeat('a', 32) . '.png';

        $a->setImages([$ok, $ok]);
        self::assertSame([$ok], $a->getImages(), 'Doppelte werden entfernt');

        $a->setImages([]);
        self::assertSame([], $a->getImages());

        foreach ([
            'https://evil.example/x.png',                                // fremde URL
            'javascript:alert(1)',
            '/uploads/announcements/../../.env',                         // Pfad-Trick
            '/uploads/widget/' . str_repeat('a', 32) . '.png',           // anderer Ordner
            '/uploads/announcements/' . str_repeat('a', 32) . '.svg',    // SVG nicht erlaubt
        ] as $bad) {
            try {
                $a->setImages([$bad]);
                self::fail("Akzeptiert: $bad");
            } catch (\DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $five = array_map(static fn ($i) => '/uploads/announcements/' . str_repeat((string) $i, 32) . '.jpg', range(1, 5));
        $this->expectException(\DomainException::class);
        $a->setImages($five);
    }

    #[DataProvider('invalid')]
    public function testValidation(string $title, string $body, string $category): void
    {
        $this->expectException(\DomainException::class);
        new Announcement($title, $body, $category);
    }

    public static function invalid(): iterable
    {
        yield 'leerer Titel'      => ['  ', 'Text', 'info'];
        yield 'Titel zu lang'     => [str_repeat('a', 141), 'Text', 'info'];
        yield 'leerer Text'       => ['Titel', ' ', 'info'];
        yield 'Text zu lang'      => ['Titel', str_repeat('a', 4001), 'info'];
        yield 'falsche Kategorie' => ['Titel', 'Text', 'werbung'];
    }
}
