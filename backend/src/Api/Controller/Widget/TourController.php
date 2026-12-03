<?php

declare(strict_types=1);

namespace App\Api\Controller\Widget;

use App\Module\Tenant\Application\TenantEntitlements;
use App\Module\Tenant\Infrastructure\Persistence\DoctrineTenantRepository;
use App\Module\Tour\Application\TourSceneManager;
use App\Module\Tour\Domain\Entity\TourScene;
use App\Module\Tour\Domain\Repository\TourSceneRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * GET /api/v1/widget/tour/{publicKey}
 * Öffentlicher Rundgang fürs Buchungs-Widget — gruppiert nach Raum.
 * Wird erst geladen, wenn der Gast den Rundgang öffnet (nicht Teil von /config),
 * damit das Widget beim Start nicht unnötig Daten zieht.
 *
 * Leer, wenn das Add-on fehlt, der Rundgang im Widget ausgeschaltet ist oder
 * es keine Standpunkte gibt. Ausgeliefert werden nur Anzeige-Felder.
 */
#[Route('/tour')]
class TourController extends AbstractController
{
    public function __construct(
        private readonly DoctrineTenantRepository     $tenants,
        private readonly TourSceneRepositoryInterface $scenes,
        private readonly TenantEntitlements           $entitlements,
    ) {}

    #[Route('/{publicKey}', name: 'widget_tour', methods: ['GET'])]
    public function show(string $publicKey): JsonResponse
    {
        $tenant = $this->tenants->findByPublicKey($publicKey);
        if ($tenant === null || !$tenant->isActive()) {
            return $this->json(['error' => 'Restaurant nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $enabled = (bool) ($tenant->getUiSettings()['widgetFunctional']['virtualTour'] ?? false)
            && $this->entitlements->hasAddon($tenant, 'rundgang');
        if (!$enabled) {
            return $this->json(['venues' => []]);
        }

        $venues   = [];
        $tableIds = [];
        foreach ($this->scenes->findPublicByTenant($tenant) as $s) {
            $vid = $s->getVenue()->getId()->toRfc4122();
            $venues[$vid]   ??= ['venueId' => $vid, 'venueName' => $s->getVenue()->getName(), 'scenes' => []];
            $tableIds[$vid] ??= TourSceneManager::tableIdsOf($s->getVenue());
            $venues[$vid]['scenes'][] = self::serialize($s, $tableIds[$vid]);
        }

        $response = $this->json(['venues' => array_values($venues)]);
        // Kurzes Caching: Rundgänge ändern sich selten, das Widget läuft auf fremden Seiten.
        $response->setPublic();
        $response->setMaxAge(300);

        return $response;
    }

    /**
     * Tisch-Markierungen nur mit Tischen, die es im Tischplan noch gibt. Ob ein Tisch
     * zum gewählten Termin frei ist, entscheidet das Widget mit denselben Daten wie
     * beim 2D-Tischplan (Availability-Endpoint) — hier wird bewusst KEINE Belegung
     * ausgeliefert, der Rundgang wird 5 min gecacht.
     *
     * @param list<int> $tableIds
     * @return array<string, mixed>
     */
    private static function serialize(TourScene $s, array $tableIds): array
    {
        return [
            'id'           => $s->getId()->toRfc4122(),
            'name'         => $s->getName(),
            'imageUrl'     => $s->getImageUrl(),
            'previewUrl'   => $s->getPreviewUrl(),
            'isStart'      => $s->isStart(),
            'initialYaw'   => $s->getInitialYaw(),
            'initialPitch' => $s->getInitialPitch(),
            'links'        => $s->getLinks(),
            'tableMarkers' => $s->getTableMarkersFor($tableIds),
        ];
    }
}
