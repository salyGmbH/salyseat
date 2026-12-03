<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Tour;

use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Tour\Domain\Entity\TourScene;
use App\Module\Venue\Domain\Entity\Venue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TourSceneTest extends TestCase
{
    private Venue $venue;

    protected function setUp(): void
    {
        $this->venue = new Venue(new Tenant('Restaurant A', 'restaurant-a'), 'Saal', 'restaurant');
    }

    private function scene(string $name = 'Eingang'): TourScene
    {
        $dir = '/uploads/tours/' . $this->venue->getTenant()->getId()->toRfc4122() . '/';

        return new TourScene($this->venue, $name, $dir . str_repeat('a', 32) . '.jpg', $dir . str_repeat('b', 32) . '.webp', 0);
    }

    public function testTenantIsTakenFromVenue(): void
    {
        self::assertSame($this->venue->getTenant(), $this->scene()->getTenant());
    }

    public function testRejectsForeignImageUrl(): void
    {
        $this->expectException(\DomainException::class);
        new TourScene($this->venue, 'X', 'https://evil.example/pano.jpg', '/uploads/tours/x.jpg', 0);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidNames(): iterable
    {
        yield 'leer'      => ['   '];
        yield 'zu lang'   => [str_repeat('x', TourScene::MAX_NAME + 1)];
    }

    #[DataProvider('invalidNames')]
    public function testRejectsInvalidName(string $name): void
    {
        $this->expectException(\DomainException::class);
        $this->scene($name);
    }

    public function testInitialViewIsNormalized(): void
    {
        $s = $this->scene();
        $s->setInitialView(3 * M_PI / 2, 5.0); // 270° → -90°, Pitch über Zenit → π/2

        self::assertEqualsWithDelta(-M_PI / 2, $s->getInitialYaw(), 0.001);
        self::assertEqualsWithDelta(M_PI / 2, $s->getInitialPitch(), 0.001);
    }

    public function testNonFiniteViewFallsBackToZero(): void
    {
        $s = $this->scene();
        $s->setInitialView(NAN, INF);

        self::assertSame(0.0, $s->getInitialYaw());
        self::assertSame(0.0, $s->getInitialPitch());
    }

    public function testSetLinksAcceptsSiblingTargets(): void
    {
        $a = $this->scene('A');
        $b = $this->scene('B');
        $bId = $b->getId()->toRfc4122();

        $a->setLinks([['target' => strtoupper($bId), 'yaw' => 0.5, 'pitch' => -0.1]], [$a->getId()->toRfc4122(), $bId]);

        self::assertSame([['target' => $bId, 'yaw' => 0.5, 'pitch' => -0.1]], $a->getLinks());
    }

    public function testLinkToUnknownTargetIsRejected(): void
    {
        $a = $this->scene();
        $this->expectException(\DomainException::class);
        $a->setLinks([['target' => '0190f0a0-0000-7000-8000-000000000001', 'yaw' => 0, 'pitch' => 0]], [$a->getId()->toRfc4122()]);
    }

    public function testLinkToSelfIsRejected(): void
    {
        $a  = $this->scene();
        $id = $a->getId()->toRfc4122();
        $this->expectException(\DomainException::class);
        $a->setLinks([['target' => $id, 'yaw' => 0, 'pitch' => 0]], [$id]);
    }

    public function testDuplicateTargetIsRejected(): void
    {
        $a   = $this->scene('A');
        $bId = $this->scene('B')->getId()->toRfc4122();
        $this->expectException(\DomainException::class);
        $a->setLinks([
            ['target' => $bId, 'yaw' => 0, 'pitch' => 0],
            ['target' => $bId, 'yaw' => 1, 'pitch' => 0],
        ], [$bId]);
    }

    public function testMalformedLinkIsRejected(): void
    {
        $a = $this->scene();
        $this->expectException(\DomainException::class);
        $a->setLinks([['target' => 'x', 'yaw' => 'links']], ['x']);
    }

    public function testTooManyLinksAreRejected(): void
    {
        $a       = $this->scene();
        $targets = [];
        $links   = [];
        for ($i = 0; $i <= TourScene::MAX_LINKS; $i++) {
            $id        = $this->scene('S' . $i)->getId()->toRfc4122();
            $targets[] = $id;
            $links[]   = ['target' => $id, 'yaw' => 0, 'pitch' => 0];
        }
        $this->expectException(\DomainException::class);
        $a->setLinks($links, $targets);
    }

    public function testRemoveLinksTo(): void
    {
        $a   = $this->scene('A');
        $bId = $this->scene('B')->getId()->toRfc4122();
        $cId = $this->scene('C')->getId()->toRfc4122();
        $a->setLinks([['target' => $bId, 'yaw' => 0, 'pitch' => 0], ['target' => $cId, 'yaw' => 1, 'pitch' => 0]], [$bId, $cId]);

        self::assertTrue($a->removeLinksTo($bId));
        self::assertSame([$cId], array_column($a->getLinks(), 'target'));
        self::assertFalse($a->removeLinksTo($bId));
    }

    public function testTableMarkersAcceptTablesOfThisVenue(): void
    {
        $s = $this->scene();
        $s->setTableMarkers([['tableId' => '4', 'yaw' => 4.0, 'pitch' => -0.3]], [1, 4, 7]);

        self::assertSame(4, $s->getTableMarkers()[0]['tableId']);
        self::assertEqualsWithDelta(4.0 - 2 * M_PI, $s->getTableMarkers()[0]['yaw'], 0.001);
    }

    public function testTableMarkerForUnknownTableIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        $this->scene()->setTableMarkers([['tableId' => 99, 'yaw' => 0, 'pitch' => 0]], [1, 2]);
    }

    public function testSameTableTwiceInOneSceneIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        $this->scene()->setTableMarkers([
            ['tableId' => 1, 'yaw' => 0, 'pitch' => 0],
            ['tableId' => 1, 'yaw' => 1, 'pitch' => 0],
        ], [1]);
    }

    public function testMalformedTableMarkerIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        $this->scene()->setTableMarkers([['tableId' => 'A1', 'yaw' => 0, 'pitch' => 0]], [1]);
    }

    public function testMarkersOfDeletedTablesAreHiddenForGuests(): void
    {
        $s = $this->scene();
        $s->setTableMarkers([
            ['tableId' => 1, 'yaw' => 0, 'pitch' => 0],
            ['tableId' => 2, 'yaw' => 1, 'pitch' => 0],
        ], [1, 2]);

        // Tisch 2 wurde danach im Tischplan gelöscht
        self::assertSame([1], array_column($s->getTableMarkersFor([1, 3]), 'tableId'));
        self::assertCount(2, $s->getTableMarkers(), 'Admin sieht weiterhin beide, um die verwaiste zu entfernen');
    }
}
