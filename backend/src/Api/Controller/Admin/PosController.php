<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Api\Security\Attribute\RequiresAddon;
use App\Api\Security\Attribute\RequiresStaffPermission;
use App\Module\Pos\Application\PosClientFactory;
use App\Module\Pos\Domain\Entity\PosSyncState;
use App\Module\Pos\Domain\Exception\PosAuthException;
use App\Module\Pos\Domain\Exception\PosException;
use App\Module\Pos\Domain\PosCredentials;
use App\Module\Pos\Infrastructure\Persistence\DoctrinePosReceiptRepository;
use App\Module\Pos\Infrastructure\Persistence\DoctrinePosSyncStateRepository;
use App\Module\Staff\Domain\Permission\StaffPermission;
use App\Module\Tenant\Infrastructure\Persistence\DoctrineTenantRepository;
use App\Module\User\Domain\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Kassenschnittstelle (Add-on "pos"): Zugangsdaten, Verbindungstest, Sync-Status.
 * Die Kasse wird ausschließlich gelesen — Abruf läuft im Hintergrund
 * (app:pos:sync), hier nur Einrichtung und Anzeige.
 */
#[Route('/pos')]
// Abo-Grenze serverseitig: ohne gebuchtes Add-on 403 (EntitlementSubscriber).
#[RequiresAddon('pos')]
class PosController extends AbstractController
{
    public function __construct(
        private readonly DoctrineTenantRepository $tenants,
        private readonly DoctrinePosSyncStateRepository $states,
        private readonly DoctrinePosReceiptRepository $receipts,
        private readonly PosClientFactory $clients,
        private readonly RateLimiterFactory $posConnectionTestLimiter,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route('/config', name: 'admin_pos_config_get', methods: ['GET'])]
    public function getConfig(#[CurrentUser] User $user): JsonResponse
    {
        $creds = PosCredentials::fromStored($user->getTenant()->getPosConfig());

        return $this->json($creds?->masked() ?? ['provider' => null, 'complete' => false]);
    }

    #[Route('/config', name: 'admin_pos_config_put', methods: ['PUT'])]
    #[RequiresStaffPermission(StaffPermission::EINSTELLUNGEN_KONTO)]
    public function putConfig(#[CurrentUser] User $user, Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return $this->json(['error' => 'Invalid JSON'], Response::HTTP_BAD_REQUEST);
        }

        $tenant   = $user->getTenant();
        $existing = PosCredentials::fromStored($tenant->getPosConfig());

        try {
            $creds = PosCredentials::fromInput($data, $existing);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $tenant->setPosConfig($creds?->toArray());
        $this->tenants->save($tenant);

        // Anderes Kassenkonto (oder getrennt): Delta-Merkmale und übernommene
        // Belege gehören zum alten Konto — verwerfen, sonst mischen sich die Umsätze.
        $accountChanged = $creds === null
            || $existing === null
            || $existing->provider !== $creds->provider
            || $existing->accountName !== $creds->accountName;

        // Neue Zugangsdaten: Pause/Backoff aufheben, nächster Lauf darf sofort.
        $state = $this->states->findForTenant($tenant);
        if ($state !== null) {
            $state->reset(resetCursors: $accountChanged);
            $this->states->save($state);
        }
        if ($accountChanged) {
            $this->receipts->deleteForTenant((string) $tenant->getId());
        }

        // Audit-Trail ohne Secrets: wer hat wann welches Kassensystem verbunden/getrennt.
        $this->logger->info($creds === null ? 'Kassenschnittstelle getrennt' : 'Kassenschnittstelle gespeichert', [
            'tenantId'       => (string) $tenant->getId(),
            'userId'         => (string) $user->getId(),
            'provider'       => $creds?->provider ?? $existing?->provider,
            'complete'       => $creds?->isComplete() ?? false,
            'accountChanged' => $accountChanged,
        ]);

        return $this->json($creds?->masked() ?? ['provider' => null, 'complete' => false]);
    }

    /**
     * Verbindung testen: genau EIN lesender Minimal-Abruf (1 Beleg). Rate-limitiert,
     * da jeder Klick beim Kassenanbieter zählt. Hebt bei Erfolg eine Auth-Pause auf.
     */
    #[Route('/test', name: 'admin_pos_test', methods: ['POST'])]
    #[RequiresStaffPermission(StaffPermission::EINSTELLUNGEN_KONTO)]
    public function test(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();

        if (!$this->posConnectionTestLimiter->create((string) $tenant->getId())->consume()->isAccepted()) {
            return $this->json(
                ['ok' => false, 'error' => 'Zu viele Tests in kurzer Zeit. Bitte in ein paar Minuten erneut versuchen.'],
                Response::HTTP_TOO_MANY_REQUESTS,
            );
        }

        $client = $this->clients->forTenant($tenant);
        if ($client === null) {
            return $this->json(['ok' => false, 'error' => 'Bitte zuerst Kontoname, Passwort und API-Key speichern.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $client->readReceipts(null, null, 1);
        } catch (PosAuthException $e) {
            return $this->json(['ok' => false, 'auth' => true, 'error' => 'Zugangsdaten wurden von der Kasse abgelehnt. Bitte Kontoname, Passwort und API-Key prüfen.']);
        } catch (PosException $e) {
            $this->logger->warning('Kassenschnittstelle: Verbindungstest fehlgeschlagen', [
                'tenantId' => (string) $tenant->getId(), 'error' => $e->getMessage(),
            ]);

            return $this->json(['ok' => false, 'error' => $e->getMessage()]);
        }

        // Test erfolgreich: eine Auth-Pause aufheben (Delta-Merkmale bleiben).
        $state = $this->states->findForTenant($tenant);
        if ($state !== null && $state->getPausedReason() !== null) {
            $state->reset(resetCursors: false);
            $this->states->save($state);
        }

        return $this->json(['ok' => true]);
    }

    /** Sync-Status für die Einstellungsseite. */
    #[Route('/status', name: 'admin_pos_status', methods: ['GET'])]
    public function status(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        $state  = $this->states->findForTenant($tenant);

        return $this->json([
            'lastSuccessAt' => $state?->getLastSuccessAt()?->format(\DATE_ATOM),
            'lastAttemptAt' => $state?->getLastAttemptAt()?->format(\DATE_ATOM),
            'nextSyncAt'    => $state?->getNextSyncAt()?->format(\DATE_ATOM),
            'failures'      => $state?->getConsecutiveFailures() ?? 0,
            'lastError'     => $state?->getLastError(),
            'paused'        => $state?->getPausedReason() === PosSyncState::PAUSED_AUTH,
            'receiptCount'  => $this->receipts->countForTenant((string) $tenant->getId()),
        ]);
    }
}
