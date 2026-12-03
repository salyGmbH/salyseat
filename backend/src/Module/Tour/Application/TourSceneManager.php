<?php

declare(strict_types=1);

namespace App\Module\Tour\Application;

use App\Module\Tour\Domain\Entity\TourScene;
use App\Module\Tour\Domain\Repository\TourSceneRepositoryInterface;
use App\Module\Venue\Domain\Entity\Venue;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Use-Cases des virtuellen Rundgangs (Admin): Standpunkt anlegen, bearbeiten,
 * sortieren, löschen. Hält die Regeln, die mehrere Standpunkte betreffen:
 *  - genau ein Start-Standpunkt pro Venue (sobald es Standpunkte gibt),
 *  - Pfeile zeigen nur auf Standpunkte desselben Venues,
 *  - beim Löschen verschwinden Pfeile dorthin und die Bilddateien.
 *
 * Mandanten-Prüfung (Venue/Standpunkt gehört zum eingeloggten Tenant) macht der
 * Controller, bevor er hier aufruft.
 */
final class TourSceneManager
{
    public const MAX_SCENES_PER_VENUE = 30;

    public function __construct(
        private readonly TourSceneRepositoryInterface $scenes,
        private readonly TourImageStorageInterface    $storage,
        private readonly EntityManagerInterface       $em,
        private readonly LoggerInterface              $logger,
    ) {}

    /** @throws \DomainException */
    public function create(Venue $venue, string $name, UploadedFile $image, UploadedFile $preview): TourScene
    {
        $count = $this->scenes->countByVenue($venue);
        if ($count >= self::MAX_SCENES_PER_VENUE) {
            throw new \DomainException(sprintf('Pro Raum sind maximal %d Standpunkte möglich.', self::MAX_SCENES_PER_VENUE));
        }

        $tenant     = $venue->getTenant();
        $imageUrl   = $this->storage->storePanorama($tenant, $image);
        try {
            $previewUrl = $this->storage->storePreview($tenant, $preview);
        } catch (\DomainException $e) {
            // Panorama lag schon auf der Platte — nicht als Datei-Leiche zurücklassen.
            $this->storage->delete($tenant, $imageUrl);
            throw $e;
        }

        try {
            $scene = new TourScene($venue, $name, $imageUrl, $previewUrl, $count);
            // Der erste Standpunkt eines Raums ist automatisch der Einstieg.
            $scene->markAsStart($count === 0);
            $this->scenes->save($scene);
        } catch (\Throwable $e) {
            $this->storage->delete($tenant, $imageUrl);
            $this->storage->delete($tenant, $previewUrl);
            throw $e;
        }

        return $scene;
    }

    /**
     * Teil-Update: nur übergebene Felder werden geändert.
     *
     * @param array{name?: mixed, initialYaw?: mixed, initialPitch?: mixed, links?: mixed, tableMarkers?: mixed, isStart?: mixed} $data
     * @throws \DomainException
     */
    public function update(TourScene $scene, array $data): TourScene
    {
        if (array_key_exists('name', $data)) {
            $scene->rename((string) $data['name']);
        }
        if (array_key_exists('initialYaw', $data) || array_key_exists('initialPitch', $data)) {
            $scene->setInitialView(
                (float) ($data['initialYaw'] ?? $scene->getInitialYaw()),
                (float) ($data['initialPitch'] ?? $scene->getInitialPitch()),
            );
        }

        $siblings = $this->scenes->findByVenue($scene->getVenue());

        if (array_key_exists('links', $data)) {
            if (!is_array($data['links'])) {
                throw new \DomainException('Ungültige Pfeile im Rundgang.');
            }
            $validIds = array_map(static fn (TourScene $s) => $s->getId()->toRfc4122(), $siblings);
            $scene->setLinks(array_values($data['links']), $validIds);
        }

        if (array_key_exists('tableMarkers', $data)) {
            if (!is_array($data['tableMarkers'])) {
                throw new \DomainException('Ungültige Tisch-Markierungen.');
            }
            $scene->setTableMarkers(array_values($data['tableMarkers']), self::tableIdsOf($scene->getVenue()));
        }

        // Start-Standpunkt umsetzen: alle anderen verlieren das Flag. Abwählen ist
        // nicht möglich (es muss immer einen Einstieg geben) — dafür einen anderen wählen.
        if (!empty($data['isStart']) && !$scene->isStart()) {
            foreach ($siblings as $other) {
                if ($other->isStart() && $other !== $scene) {
                    $other->markAsStart(false);
                }
            }
            $scene->markAsStart(true);
        }

        $this->em->flush();

        return $scene;
    }

    /**
     * Neue Reihenfolge. Unbekannte IDs werden ignoriert, fehlende behalten ihren
     * Platz hinter den sortierten — ein veralteter Client kann so nichts "verlieren".
     *
     * @param list<string> $orderedIds
     */
    public function reorder(Venue $venue, array $orderedIds): void
    {
        $byId = [];
        foreach ($this->scenes->findByVenue($venue) as $s) {
            $byId[$s->getId()->toRfc4122()] = $s;
        }

        $pos = 0;
        foreach ($orderedIds as $id) {
            $id = strtolower((string) $id);
            if (isset($byId[$id])) {
                $byId[$id]->moveTo($pos++);
                unset($byId[$id]);
            }
        }
        foreach ($byId as $rest) {
            $rest->moveTo($pos++);
        }

        $this->em->flush();
    }

    /**
     * Technische Tisch-IDs aus dem Tischplan des Raums (venues.layout.tables[].id).
     *
     * @return list<int>
     */
    public static function tableIdsOf(Venue $venue): array
    {
        $ids = [];
        foreach ($venue->getLayout()['tables'] ?? [] as $t) {
            if (is_array($t) && is_numeric($t['id'] ?? null)) {
                $ids[] = (int) $t['id'];
            }
        }

        return $ids;
    }

    public function delete(TourScene $scene): void
    {
        $id      = $scene->getId()->toRfc4122();
        $tenant  = $scene->getTenant();
        $files   = [$scene->getImageUrl(), $scene->getPreviewUrl()];
        $wasStart = $scene->isStart();

        $remaining = array_values(array_filter(
            $this->scenes->findByVenue($scene->getVenue()),
            static fn (TourScene $s) => $s !== $scene,
        ));
        foreach ($remaining as $other) {
            $other->removeLinksTo($id);
        }
        // Einstieg gelöscht → der nächste in der Reihenfolge übernimmt.
        if ($wasStart && $remaining !== []) {
            $remaining[0]->markAsStart(true);
        }

        $this->scenes->delete($scene); // flusht auch die Änderungen an den anderen

        // Dateien erst NACH erfolgreichem DB-Löschen entfernen — umgekehrt würde ein
        // DB-Fehler einen Standpunkt ohne Bild hinterlassen.
        foreach ($files as $url) {
            $this->storage->delete($tenant, $url);
        }

        $this->logger->info('Rundgang-Standpunkt gelöscht', [
            'tenant_id' => $tenant->getId()->toRfc4122(),
            'venue_id'  => $scene->getVenue()->getId()->toRfc4122(),
            'scene_id'  => $id,
        ]);
    }
}
