<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Module\Staff\Infrastructure\Persistence\DoctrineStaffRepository;
use App\Module\Tenant\Infrastructure\Persistence\DoctrineTenantRepository;
use App\Module\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

#[Route('/tenant/settings')]
class TenantSettingsController extends AbstractController
{
    public function __construct(
        private readonly DoctrineTenantRepository $tenants,
        private readonly DoctrineStaffRepository  $staff,
    ) {}

    #[Route('', name: 'admin_tenant_settings_get', methods: ['GET'])]
    public function get(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json([]);
        }

        $settings = $tenant->getUiSettings() ?? [];
        // Public Key immer mitliefern — wird im Admin für den Embed-Code benötigt.
        $settings['_publicKey'] = $tenant->getPublicKey();
        // Kontodaten liegen in einer eigenen Tenant-Spalte (nicht in uiSettings),
        // damit Superadmin und Tenant-Admin dieselbe Quelle lesen/schreiben —
        // hier genau wie _publicKey ins generische Settings-Objekt eingemischt.
        $settings['bankDetails'] = $tenant->getBankDetails();

        return $this->json($settings);
    }

    #[Route('', name: 'admin_tenant_settings_put', methods: ['PUT'])]
    public function put(#[CurrentUser] User $user, Request $request): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'No tenant'], 400);
        }

        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return $this->json(['error' => 'Invalid JSON'], 400);
        }

        // Die Berechtigungs-Matrix (Rechte-Seite) ist Teil desselben generischen
        // Settings-Objekts, das jede Einstellungsseite komplett mit-sendet — daher
        // reicht ein Prüfen auf "kommt 'permissions' im Payload vor" nicht, das
        // wäre bei jedem Speichern der Fall. Es zählt nur, ob sich der Wert
        // tatsächlich ändert.
        $existing            = $tenant->getUiSettings() ?? [];
        $incomingPermissions = $data['permissions'] ?? null;
        $existingPermissions = $existing['permissions'] ?? null;

        // actingEmployeeNumber ist nur Autorisierungs-Metadaten, kein Settings-Wert.
        $actingEmployeeNumber = (int) ($data['actingEmployeeNumber'] ?? 0);
        unset($data['actingEmployeeNumber']);

        // Kontodaten leben in einer eigenen Tenant-Spalte, nicht in uiSettings —
        // separat behandeln statt in den generischen Merge laufen zu lassen,
        // sonst würde 'bankDetails' unnötig auch in uiSettings landen. Jede
        // andere Einstellungsseite sendet 'bankDetails' beim Speichern ihres
        // eigenen Bereichs unverändert mit (kommt ja aus demselben GET-Snapshot
        // zurück) — das Setzen auf denselben Wert ist ein No-Op.
        if (array_key_exists('bankDetails', $data)) {
            $tenant->setBankDetails($data['bankDetails'] ?: null);
        }
        unset($data['bankDetails']);

        if ($incomingPermissions !== null
            && json_encode($incomingPermissions) !== json_encode($existingPermissions)
        ) {
            $staff = $actingEmployeeNumber > 0
                ? $this->staff->findActiveByTenantAndNumber($tenant, $actingEmployeeNumber)
                : null;

            if ($staff === null || $staff->getRole() !== 'admin') {
                return $this->json(
                    ['error' => 'Nur Mitarbeiter mit der Rolle Admin dürfen Berechtigungen ändern.'],
                    Response::HTTP_FORBIDDEN,
                );
            }
        }

        // Top-Level-Merge statt Ersetzen: jede Einstellungsseite lädt beim Öffnen
        // ihren eigenen Snapshot und sendet ihn beim Speichern komplett wieder mit.
        // Bleibt eine Seite länger offen (z.B. ein Tab im Hintergrund) während auf
        // einer anderen Seite zwischenzeitlich gespeichert wird, wäre ihr Snapshot
        // veraltet — ein reines "Ersetzen" hätte dann die zwischenzeitlich
        // gespeicherten Top-Level-Keys (z.B. widgetDesign, speisekarteKonfiguration)
        // wieder gelöscht. Ein Merge macht das unabhängig vom Snapshot-Alter sicher.
        $tenant->setUiSettings([...$existing, ...$data]);
        $this->tenants->save($tenant);

        $response = $tenant->getUiSettings() ?? [];
        $response['bankDetails'] = $tenant->getBankDetails();

        return $this->json($response);
    }

    // Plan-Wechsel läuft ab jetzt ausschließlich über die Superadmin
    // (siehe SuperAdmin\TenantsController::updatePlan) — kein Tenant-Self-
    // Service mehr, analog zu den Add-ons (siehe Kommentar dort in der Historie).
    // Der bisherige PATCH /tenant/settings/plan-Endpoint wurde entfernt statt
    // nur im Frontend versteckt, damit ein Tenant nicht per direktem API-Call
    // trotzdem noch selbst upgraden/downgraden kann.
}
