<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Module\Audit\Application\AuditActorResolver;
use App\Module\Audit\Application\AuditLogger;
use App\Module\Audit\Application\StaffIdCheckPolicy;
use App\Module\Audit\Domain\Entity\AuditLogEntry;
use App\Module\Staff\Infrastructure\Persistence\DoctrineStaffRepository;
use App\Module\Tenant\Application\Audit\PackagesAuditDiff;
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
    /** Top-Level-Keys in uiSettings, die nur der Server/Superadmin schreiben darf. */
    // essenswuenscheKarte: nur über PreorderMenuController (eigene Validierung, und ein
    // veralteter Snapshot einer anderen Settings-Seite darf die Gerichteliste nicht überschreiben).
    // 'onboarding': Zustand der Einrichtungs-Checkliste (OnboardingController) — sonst
    // überschriebe jede Einstellungsseite ihn beim Speichern mit ihrem alten Stand.
    private const SERVER_MANAGED_KEYS = ['addons', '_publicKey', 'essenswuenscheKarte', 'onboarding'];

    public function __construct(
        private readonly DoctrineTenantRepository $tenants,
        private readonly DoctrineStaffRepository  $staff,
        private readonly AuditActorResolver       $actorResolver,
        private readonly AuditLogger              $auditLogger,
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
        // Mitarbeiter-ID-Abfrage-Konfiguration wird genauso geschützt wie die
        // Berechtigungs-Matrix — sonst könnte jeder eingeloggte Mitarbeiter die
        // Abfrage einfach abschalten, bevor er storniert.
        $incomingStaffIdCheck = $data['staffIdCheck'] ?? null;
        $existingStaffIdCheck = $existing['staffIdCheck'] ?? null;

        // actingEmployeeNumber ist nur Autorisierungs-Metadaten, kein Settings-Wert.
        $actingEmployeeNumber = (int) ($data['actingEmployeeNumber'] ?? 0);
        unset($data['actingEmployeeNumber']);

        // Mitarbeiter-ID-Abfrage (Audit-Trail) — ebenfalls kein Settings-Wert.
        $actor = $this->actorResolver->resolve($user, $tenant, $data);
        unset($data['performed_by_employee_number']);

        // Packages-Änderungen für den Audit-Trail VOR dem Merge ermitteln.
        $packagesChanges = array_key_exists('packages', $data)
            ? PackagesAuditDiff::diff($existing['packages'] ?? null, $data['packages'])
            : [];

        // Serverseitig verwaltete Keys dürfen NICHT vom Tenant überschrieben werden.
        // Der Merge unten übernimmt sonst jeden Top-Level-Key des Requests — auch
        // 'addons' (bezahlte Add-ons, nur per Superadmin buchbar; steuert u. a.
        // den WhatsApp-Zugang). Ein Tenant konnte sich per direktem API-Call
        // beliebige Add-ons selbst freischalten. Das Frontend schickt beide Keys
        // aus dem GET-Snapshot unverändert mit zurück, deshalb werden sie still
        // verworfen statt mit einem Fehler abgelehnt. '_publicKey' wird nur für
        // die GET-Antwort eingemischt und gehört nicht in die gespeicherten
        // Einstellungen.
        foreach (self::SERVER_MANAGED_KEYS as $key) {
            unset($data[$key]);
        }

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

        $permissionsChanged = $incomingPermissions !== null
            && json_encode($incomingPermissions) !== json_encode($existingPermissions);
        $staffIdCheckChanged = $incomingStaffIdCheck !== null
            && json_encode($incomingStaffIdCheck) !== json_encode($existingStaffIdCheck);

        if ($permissionsChanged || $staffIdCheckChanged) {
            $staff = $actingEmployeeNumber > 0
                ? $this->staff->findActiveByTenantAndNumber($tenant, $actingEmployeeNumber)
                : null;

            if ($staff === null || $staff->getRole() !== 'admin') {
                return $this->json(
                    ['error' => $permissionsChanged
                        ? 'Nur Mitarbeiter mit der Rolle Admin dürfen Berechtigungen ändern.'
                        : 'Nur Mitarbeiter mit der Rolle Admin dürfen die Mitarbeiter-ID-Abfrage ändern.'],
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

        // Jede Einstellungsseite sendet 'packages' aus dem Snapshot mit — protokolliert
        // wird daher nur bei echter Änderung, nicht bei jedem Speichern.
        if ($packagesChanges !== []) {
            $this->auditLogger->record(StaffIdCheckPolicy::PACKAGES_SAVE, $tenant, AuditLogEntry::ENTITY_PACKAGES, $tenant->getId(), 'updated', $actor, $packagesChanges);
        }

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
