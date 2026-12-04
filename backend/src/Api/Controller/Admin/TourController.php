<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Api\Security\Attribute\RequiresStaffPermission;
use App\Module\Staff\Domain\Permission\StaffPermission;
use App\Module\Tenant\Application\TenantEntitlements;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Tour\Application\TourSceneManager;
use App\Module\Tour\Domain\Entity\TourScene;
use App\Module\Tour\Domain\Repository\TourSceneRepositoryInterface;
use App\Module\User\Domain\Entity\User;
use App\Module\Venue\Domain\Entity\Venue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * Virtueller 360°-Rundgang (Add-on "rundgang") — Pflege der Standpunkte pro Raum.
 *
 * Jeder Zugriff wird auf den Mandanten des eingeloggten Users eingeschränkt:
 * Venue per ID laden UND Tenant vergleichen, Standpunkte nur über
 * findForTenant() — fremde IDs verhalten sich wie "nicht gefunden".
 */
#[Route('/tour')]
class TourController extends AbstractController
{
    private const ADDON = 'rundgang';

    public function __construct(
        private readonly TourSceneRepositoryInterface $scenes,
        private readonly TourSceneManager             $manager,
        private readonly TenantEntitlements           $entitlements,
        private readonly EntityManagerInterface       $em,
    ) {}

    #[Route('/venues/{venueId}/scenes', name: 'admin_tour_scenes_list', methods: ['GET'])]
    public function list(string $venueId, #[CurrentUser] User $user): JsonResponse
    {
        $venue = $this->venueFor($user, $venueId);
        if ($venue === null) {
            return $this->notFound('Raum nicht gefunden.');
        }

        return $this->json(array_map(self::serialize(...), $this->scenes->findByVenue($venue)));
    }

    /** Multipart: image (Panorama), preview (Vorschau, im Browser erzeugt), name. */
    #[Route('/venues/{venueId}/scenes', name: 'admin_tour_scenes_create', methods: ['POST'])]
    #[RequiresStaffPermission(StaffPermission::EINSTELLUNGEN_GAESTE)]
    public function create(string $venueId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $venue = $this->venueFor($user, $venueId);
        if ($venue === null) {
            return $this->notFound('Raum nicht gefunden.');
        }

        $image   = $request->files->get('image');
        $preview = $request->files->get('preview');
        if (!$image instanceof UploadedFile || !$preview instanceof UploadedFile) {
            return $this->json(['error' => 'Bitte ein 360°-Foto auswählen.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $scene = $this->manager->create($venue, (string) $request->request->get('name', ''), $image, $preview);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(self::serialize($scene), Response::HTTP_CREATED);
    }

    /** JSON {ids: [...]} in neuer Reihenfolge. */
    #[Route('/venues/{venueId}/order', name: 'admin_tour_scenes_order', methods: ['PUT'])]
    #[RequiresStaffPermission(StaffPermission::EINSTELLUNGEN_GAESTE)]
    public function reorder(string $venueId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $venue = $this->venueFor($user, $venueId);
        if ($venue === null) {
            return $this->notFound('Raum nicht gefunden.');
        }
        $ids = json_decode($request->getContent(), true)['ids'] ?? null;
        if (!is_array($ids)) {
            return $this->json(['error' => 'Ungültige Reihenfolge.'], Response::HTTP_BAD_REQUEST);
        }
        $this->manager->reorder($venue, array_values($ids));

        return $this->json(array_map(self::serialize(...), $this->scenes->findByVenue($venue)));
    }

    /** Teil-Update: name, initialYaw/initialPitch, links, tableMarkers, isStart. */
    #[Route('/scenes/{id}', name: 'admin_tour_scenes_update', methods: ['PATCH'])]
    #[RequiresStaffPermission(StaffPermission::EINSTELLUNGEN_GAESTE)]
    public function update(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $scene = $this->sceneFor($user, $id);
        if ($scene === null) {
            return $this->notFound('Standpunkt nicht gefunden.');
        }
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return $this->json(['error' => 'Ungültige Daten.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->manager->update($scene, $data);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Start-Wechsel betrifft auch andere Standpunkte → komplette Liste zurück.
        return $this->json(array_map(self::serialize(...), $this->scenes->findByVenue($scene->getVenue())));
    }

    #[Route('/scenes/{id}', name: 'admin_tour_scenes_delete', methods: ['DELETE'])]
    #[RequiresStaffPermission(StaffPermission::EINSTELLUNGEN_GAESTE)]
    public function delete(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $scene = $this->sceneFor($user, $id);
        if ($scene === null) {
            return $this->notFound('Standpunkt nicht gefunden.');
        }
        $venue = $scene->getVenue();
        $this->manager->delete($scene);

        return $this->json(array_map(self::serialize(...), $this->scenes->findByVenue($venue)));
    }

    /** Tenant + Add-on prüfen; wirft FeatureNotIncludedException (→ 403 via EntitlementSubscriber). */
    private function tenantFor(User $user): ?Tenant
    {
        $tenant = $user->getTenant();
        if ($tenant !== null) {
            $this->entitlements->assertAddon($tenant, self::ADDON);
        }

        return $tenant;
    }

    private function venueFor(User $user, string $venueId): ?Venue
    {
        $tenant = $this->tenantFor($user);
        if ($tenant === null || !Uuid::isValid($venueId)) {
            return null;
        }
        $venue = $this->em->getRepository(Venue::class)->find(Uuid::fromString($venueId));

        return $venue !== null && $venue->getTenant()->getId()->equals($tenant->getId()) ? $venue : null;
    }

    private function sceneFor(User $user, string $id): ?TourScene
    {
        $tenant = $this->tenantFor($user);
        if ($tenant === null || !Uuid::isValid($id)) {
            return null;
        }

        return $this->scenes->findForTenant(Uuid::fromString($id), $tenant);
    }

    private function notFound(string $message): JsonResponse
    {
        return $this->json(['error' => $message], Response::HTTP_NOT_FOUND);
    }

    /** @return array<string, mixed> */
    public static function serialize(TourScene $s): array
    {
        return [
            'id'           => $s->getId()->toRfc4122(),
            'venueId'      => $s->getVenue()->getId()->toRfc4122(),
            'name'         => $s->getName(),
            'imageUrl'     => $s->getImageUrl(),
            'previewUrl'   => $s->getPreviewUrl(),
            'position'     => $s->getPosition(),
            'isStart'      => $s->isStart(),
            'initialYaw'   => $s->getInitialYaw(),
            'initialPitch' => $s->getInitialPitch(),
            'links'        => $s->getLinks(),
            // Admin sieht ALLE Markierungen — auch die verwaister Tische, damit
            // das UI sie als "Tisch existiert nicht mehr" anzeigen und entfernen kann.
            'tableMarkers' => $s->getTableMarkers(),
        ];
    }
}
