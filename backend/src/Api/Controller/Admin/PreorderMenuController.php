<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Api\Security\Attribute\RequiresStaffPermission;
use App\Module\Staff\Domain\Permission\StaffPermission;
use App\Module\Tenant\Application\Menu\MenuPdfExtractorInterface;
use App\Module\Tenant\Application\Menu\PreorderMenuSanitizer;
use App\Module\Tenant\Application\Menu\PreorderMenuSource;
use App\Module\Tenant\Application\TenantEntitlements;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Tenant\Infrastructure\Persistence\DoctrineTenantRepository;
use App\Module\User\Domain\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Eigene Gerichteliste für die Essenswünsche — für Restaurants, die ihre
 * Speisekarte nicht im Speisekarten-Editor, sondern als eigene PDF pflegen.
 *
 *  GET  /admin/preorder-menu          → gespeicherte Liste + Status
 *  POST /admin/preorder-menu/import   → PDF hochladen, lokale Erkennung schlägt Gerichte vor (NICHT gespeichert)
 *  PUT  /admin/preorder-menu          → geprüfte/bearbeitete Liste speichern
 *
 * Gespeichert in tenant.uiSettings.essenswuenscheKarte — bewusst NICHT über den
 * generischen Settings-Endpunkt (dort serverseitig gesperrt), damit ein veralteter
 * Settings-Snapshot einer anderen Seite die Liste nicht überschreibt.
 */
#[Route('/preorder-menu')]
class PreorderMenuController extends AbstractController
{
    /** Speisekarten sind selten größer; schützt CPU/Speicher beim lokalen Auslesen (OCR). */
    private const MAX_PDF_BYTES = 15 * 1024 * 1024;

    public function __construct(
        private readonly DoctrineTenantRepository $tenants,
        private readonly TenantEntitlements $entitlements,
        private readonly MenuPdfExtractorInterface $extractor,
        private readonly RateLimiterFactory $menuImportLimiter,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route('', name: 'admin_preorder_menu_get', methods: ['GET'])]
    public function get(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->tenantWithAddon($user);
        if ($tenant instanceof JsonResponse) return $tenant;

        $ui = $tenant->getUiSettings() ?? [];

        return $this->json([
            'source'          => PreorderMenuSource::source($ui),
            'sections'        => $ui['essenswuenscheKarte']['sections'] ?? [],
            'updatedAt'       => $ui['essenswuenscheKarte']['updatedAt'] ?? null,
            'importAvailable' => $this->extractor->isAvailable(),
        ]);
    }

    #[Route('/import', name: 'admin_preorder_menu_import', methods: ['POST'])]
    #[RequiresStaffPermission(StaffPermission::EINSTELLUNGEN_GAESTE)]
    public function import(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->tenantWithAddon($user);
        if ($tenant instanceof JsonResponse) return $tenant;

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return $this->json(['error' => 'Bitte eine PDF-Datei hochladen.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($file->getSize() > self::MAX_PDF_BYTES) {
            return $this->json(['error' => 'Die PDF ist zu groß (max. 15 MB).'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $binary = (string) file_get_contents($file->getPathname());
        // Inhalt prüfen statt Dateiendung/MIME-Angabe des Browsers zu vertrauen.
        if (!str_starts_with($binary, '%PDF-')) {
            return $this->json(['error' => 'Die Datei ist keine gültige PDF.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // OCR ist rechenintensiv (Sekunden pro Seite) → pro Tenant begrenzen.
        $limit = $this->menuImportLimiter->create($tenant->getId()->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            return $this->json(['error' => 'Tageslimit für PDF-Importe erreicht. Bitte morgen erneut versuchen.'], Response::HTTP_TOO_MANY_REQUESTS);
        }

        $allergenKeys = $this->allergenKeys($tenant);
        try {
            $raw = $this->extractor->extract($binary, $allergenKeys);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $sections = PreorderMenuSanitizer::normalize($raw, $allergenKeys);
        $this->logger->info('Speisekarten-PDF importiert (Vorschlag)', [
            'tenant_id' => $tenant->getId()->toRfc4122(),
            'sections'  => count($sections),
            'dishes'    => array_sum(array_map(static fn (array $s) => count($s['gerichte']), $sections)),
        ]);

        return $this->json(['sections' => $sections]);
    }

    #[Route('', name: 'admin_preorder_menu_put', methods: ['PUT'])]
    #[RequiresStaffPermission(StaffPermission::EINSTELLUNGEN_GAESTE)]
    public function put(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $this->tenantWithAddon($user);
        if ($tenant instanceof JsonResponse) return $tenant;

        $data     = json_decode($request->getContent(), true);
        $sections = PreorderMenuSanitizer::normalize(is_array($data) ? ($data['sections'] ?? []) : [], $this->allergenKeys($tenant));

        $ui = $tenant->getUiSettings() ?? [];
        $ui['essenswuenscheKarte'] = [
            'sections'  => $sections,
            'updatedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ];
        $tenant->setUiSettings($ui);
        $this->tenants->save($tenant);

        return $this->json(['sections' => $sections, 'updatedAt' => $ui['essenswuenscheKarte']['updatedAt']]);
    }

    /** Tenant mit Add-on "Speisekarte" — sonst passende Fehlerantwort. */
    private function tenantWithAddon(User $user): Tenant|JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant zugewiesen.'], Response::HTTP_FORBIDDEN);
        }
        if (!$this->entitlements->hasAddon($tenant, 'speisekarte')) {
            return $this->json(['error' => 'Für Essenswünsche wird das Add-on „Speisekarte" benötigt.'], Response::HTTP_FORBIDDEN);
        }

        return $tenant;
    }

    /** @return string[] */
    private function allergenKeys(Tenant $tenant): array
    {
        $keys = [];
        foreach ($tenant->getUiSettings()['allergene'] ?? [] as $a) {
            if (is_array($a) && is_string($a['key'] ?? null) && $a['key'] !== '') {
                $keys[] = $a['key'];
            }
        }

        return array_values(array_unique($keys));
    }
}
