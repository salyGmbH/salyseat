<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Api\Security\Attribute\RequiresAddon;
use App\Messenger\Message\SendVoucherEmail;
use App\Module\Audit\Application\AuditActorResolver;
use App\Module\Audit\Application\AuditLogger;
use App\Module\Audit\Application\StaffIdCheckPolicy;
use App\Module\Audit\Domain\Entity\AuditLogEntry;
use App\Module\User\Domain\Entity\User;
use App\Module\Voucher\Domain\Entity\Voucher;
use App\Module\Voucher\Domain\Entity\VoucherImage;
use App\Module\Voucher\Infrastructure\Persistence\DoctrineVoucherConfigRepository;
use App\Module\Voucher\Infrastructure\Persistence\DoctrineVoucherImageRepository;
use App\Module\Voucher\Infrastructure\Persistence\DoctrineVoucherRepository;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

#[Route('/vouchers')]
// Abo-Grenze serverseitig: Gutscheine (Add-on "vouchers"). Ohne Berechtigung 403 (EntitlementSubscriber).
#[RequiresAddon('vouchers')]
class VoucherController extends AbstractController
{
    public function __construct(
        private readonly DoctrineVoucherRepository       $repo,
        private readonly DoctrineVoucherImageRepository  $imageRepo,
        private readonly DoctrineVoucherConfigRepository $configRepo,
        private readonly MessageBusInterface             $bus,
        private readonly AuditActorResolver              $actorResolver,
        private readonly AuditLogger                     $auditLogger,
    ) {}

    // ── Gutscheine ─────────────────────────────────────────────────────────────

    #[Route('', name: 'admin_vouchers_list', methods: ['GET'])]
    public function list(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        return $this->json(array_map(
            function (Voucher $v) {
                if ($v->refreshExpiryStatus()) {
                    $this->repo->save($v);
                }
                return $this->serializeVoucher($v);
            },
            $this->repo->findByTenant($tenant),
        ));
    }

    #[Route('', name: 'admin_vouchers_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true) ?? [];

        $amount        = (float) ($data['amount'] ?? 0);
        $recipientName = trim((string) ($data['recipientName'] ?? ''));
        $expiresAt     = trim((string) ($data['expiresAt'] ?? ''));

        if ($amount <= 0 || $recipientName === '' || $expiresAt === '') {
            return $this->json(['error' => 'amount, recipientName und expiresAt sind Pflichtfelder.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $code = $this->generateUniqueCode();

        $voucher = new Voucher(
            $tenant,
            $code,
            $amount,
            'Manuell',
            $recipientName,
            new \DateTimeImmutable($expiresAt),
        );
        $voucher->setRecipientEmail(($data['recipientEmail'] ?? '') !== '' ? trim((string) $data['recipientEmail']) : null);
        $voucher->setMessage(($data['message'] ?? '') !== '' ? trim((string) $data['message']) : null);

        $this->repo->save($voucher);

        // emailTo: Teilmenge von ['recipient','admin'] — 'admin' schickt eine
        // Bestätigungskopie an die E-Mail des aktuell eingeloggten Admin-Users
        // (im Frontend „Mich (Admin-Bestätigung)" genannt). War bisher eine reine
        // UI-Checkbox ohne jede Wirkung auf den Versand.
        $emailTo = is_array($data['emailTo'] ?? null)
            ? array_values(array_intersect($data['emailTo'], ['recipient', 'admin']))
            : ['recipient'];

        $recipientEmail = $voucher->getRecipientEmail();
        if (in_array('recipient', $emailTo, true) && $recipientEmail !== null) {
            $this->bus->dispatch(new SendVoucherEmail(
                voucherId:     $voucher->getId()->toRfc4122(),
                code:          $voucher->getCode(),
                amount:        $voucher->getAmount(),
                recipientName: $voucher->getRecipientName(),
                toEmail:       $recipientEmail,
                buyerName:     $voucher->getBuyerName(),
                expiresAt:     $voucher->getExpiresAt()->format('d.m.Y'),
                venueName:     $tenant->getName(),
                tenantId:      $tenant->getId()->toRfc4122(),
                message:       $voucher->getMessage(),
            ));
        }

        if (in_array('admin', $emailTo, true)) {
            $this->bus->dispatch(new SendVoucherEmail(
                voucherId:     $voucher->getId()->toRfc4122(),
                code:          $voucher->getCode(),
                amount:        $voucher->getAmount(),
                recipientName: $voucher->getRecipientName(),
                toEmail:       $user->getEmail(),
                buyerName:     $voucher->getBuyerName(),
                expiresAt:     $voucher->getExpiresAt()->format('d.m.Y'),
                venueName:     $tenant->getName(),
                tenantId:      $tenant->getId()->toRfc4122(),
                message:       $voucher->getMessage(),
                headingOverride: 'Gutschein erstellt',
                introLine: sprintf(
                    'Gutschein-Bestätigung: Ein Gutschein über %s wurde für %s erstellt.',
                    number_format($voucher->getAmount(), 2, ',', '.') . ' €',
                    $voucher->getRecipientName(),
                ),
            ));
        }

        $this->auditLogger->record(
            StaffIdCheckPolicy::VOUCHER_CREATE,
            $tenant, AuditLogEntry::ENTITY_VOUCHER, $voucher->getId(), 'created',
            $this->actorResolver->resolve($user, $tenant, $data),
            ['code' => ['from' => null, 'to' => $voucher->getCode()], 'amount' => ['from' => null, 'to' => $voucher->getAmount()]],
        );

        return $this->json($this->serializeVoucher($voucher), Response::HTTP_CREATED);
    }

    #[Route('/code/{code}', name: 'admin_vouchers_lookup', methods: ['GET'])]
    public function lookupByCode(string $code, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        $voucher = $this->repo->findByCodeAndTenant($code, $tenant);
        if ($voucher === null) {
            return $this->json(['error' => 'Gutschein nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        if ($voucher->refreshExpiryStatus()) {
            $this->repo->save($voucher);
        }

        return $this->json($this->serializeVoucher($voucher));
    }

    /**
     * Löst einen Gutschein ein — komplett oder teilweise. Der Betrag wird per
     * Request-Body übergeben (`{"amount": 20}`); ohne Angabe wird wie bisher der
     * volle Restbetrag eingelöst. Solange der Restbetrag nach der Einlösung noch
     * über 0 liegt, bleibt der Gutschein 'active' und kann später erneut
     * (teil-)eingelöst werden.
     */
    #[Route('/{id}/redeem', name: 'admin_vouchers_redeem', methods: ['PUT'])]
    public function redeem(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        $voucher = $this->repo->findByIdAndTenant(Uuid::fromString($id), $tenant);
        if ($voucher === null) {
            return $this->json(['error' => 'Gutschein nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        if ($voucher->refreshExpiryStatus()) {
            $this->repo->save($voucher);
        }

        if ($voucher->getStatus() !== 'active') {
            return $this->json(['error' => 'Gutschein ist nicht mehr einlösbar.'], Response::HTTP_CONFLICT);
        }

        $data   = json_decode($request->getContent(), true) ?? [];
        $amount = isset($data['amount']) && $data['amount'] !== ''
            ? (float) $data['amount']
            : $voucher->getRemainingAmount();

        $remainingBefore = $voucher->getRemainingAmount();

        try {
            $voucher->redeemPartial($amount);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->repo->save($voucher);
        } catch (OptimisticLockException) {
            // Der Gutschein wurde zwischen dem Laden und dem Speichern bereits von
            // woanders eingelöst (z.B. zweite Kasse) — ohne dieses Locking würde
            // der zweite save() den ersten Abzug stillschweigend überschreiben und
            // in Summe könnte mehr eingelöst werden, als der Gutschein wert war.
            return $this->json([
                'error' => 'Der Gutschein wurde zwischenzeitlich bereits eingelöst. Bitte erneut prüfen.',
            ], Response::HTTP_CONFLICT);
        }

        // Erst nach erfolgreichem Speichern protokollieren — ein am Optimistic Lock
        // gescheiterter Versuch hat nichts eingelöst.
        $this->auditLogger->record(
            StaffIdCheckPolicy::VOUCHER_REDEEM,
            $tenant, AuditLogEntry::ENTITY_VOUCHER, $voucher->getId(), 'redeemed',
            $this->actorResolver->resolve($user, $tenant, $data),
            [
                'code'      => ['from' => null, 'to' => $voucher->getCode()],
                'redeemed'  => ['from' => null, 'to' => round($remainingBefore - $voucher->getRemainingAmount(), 2)],
                'remaining' => ['from' => $remainingBefore, 'to' => $voucher->getRemainingAmount()],
            ],
        );

        return $this->json($this->serializeVoucher($voucher));
    }

    #[Route('/{id}', name: 'admin_vouchers_delete', methods: ['DELETE'])]
    public function delete(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        $voucher = $this->repo->findByIdAndTenant(Uuid::fromString($id), $tenant);
        if ($voucher === null) {
            return $this->json(['error' => 'Gutschein nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        // Code/Betrag vor dem Löschen festhalten — der Audit-Eintrag überlebt den
        // Gutschein (keine FK auf vouchers), sonst wäre später nicht mehr
        // erkennbar, WELCHER Gutschein gelöscht wurde.
        $snapshot = [
            'code'      => ['from' => $voucher->getCode(), 'to' => null],
            'remaining' => ['from' => $voucher->getRemainingAmount(), 'to' => null],
        ];
        $voucherId = $voucher->getId();

        $this->repo->delete($voucher);

        $data = json_decode($request->getContent(), true) ?? [];
        $this->auditLogger->record(
            StaffIdCheckPolicy::VOUCHER_DELETE,
            $tenant, AuditLogEntry::ENTITY_VOUCHER, $voucherId, 'deleted',
            $this->actorResolver->resolve($user, $tenant, is_array($data) ? $data : []),
            $snapshot,
        );

        return $this->json(['ok' => true]);
    }

    // ── Bilder ─────────────────────────────────────────────────────────────────

    #[Route('/images', name: 'admin_vouchers_images_list', methods: ['GET'])]
    public function listImages(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        return $this->json(array_map(
            fn(VoucherImage $i) => $this->serializeImage($i),
            $this->imageRepo->findByTenant($tenant),
        ));
    }

    #[Route('/images', name: 'admin_vouchers_images_add', methods: ['POST'])]
    public function addImage(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $name = trim((string) ($data['name'] ?? ''));
        $url  = trim((string) ($data['url'] ?? ''));

        if ($name === '' || $url === '') {
            return $this->json(['error' => 'name und url sind Pflichtfelder.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $image = new VoucherImage($tenant, $name, $url);
        $this->imageRepo->save($image);

        return $this->json($this->serializeImage($image), Response::HTTP_CREATED);
    }

    #[Route('/images/{id}/toggle', name: 'admin_vouchers_images_toggle', methods: ['PATCH'])]
    public function toggleImage(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        $image = $this->imageRepo->findByIdAndTenant(Uuid::fromString($id), $tenant);
        if ($image === null) {
            return $this->json(['error' => 'Bild nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $image->toggle();
        $this->imageRepo->save($image);

        return $this->json($this->serializeImage($image));
    }

    #[Route('/images/{id}', name: 'admin_vouchers_images_delete', methods: ['DELETE'])]
    public function deleteImage(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        $image = $this->imageRepo->findByIdAndTenant(Uuid::fromString($id), $tenant);
        if ($image === null) {
            return $this->json(['error' => 'Bild nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $this->imageRepo->delete($image);

        return $this->json(['ok' => true]);
    }

    // ── Postversand-Konfiguration ──────────────────────────────────────────────

    #[Route('/postal-config', name: 'admin_vouchers_postal_config_get', methods: ['GET'])]
    public function getPostalConfig(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        $config = $this->configRepo->findOrCreateByTenant($tenant);

        return $this->json([
            'postalEnabled'      => $config->isPostalEnabled(),
            'postalShippingCost' => $config->getPostalShippingCost(),
        ]);
    }

    #[Route('/postal-config', name: 'admin_vouchers_postal_config_patch', methods: ['PATCH'])]
    public function patchPostalConfig(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        $data   = json_decode($request->getContent(), true) ?? [];
        $config = $this->configRepo->findOrCreateByTenant($tenant);

        if (array_key_exists('postalEnabled', $data)) {
            $config->setPostalEnabled((bool) $data['postalEnabled']);
        }
        if (array_key_exists('postalShippingCost', $data)) {
            $cost = $data['postalShippingCost'] !== null ? (float) $data['postalShippingCost'] : null;
            $config->setPostalShippingCost($cost !== null && $cost >= 0 ? $cost : null);
        }

        $this->configRepo->save($config);

        return $this->json([
            'postalEnabled'      => $config->isPostalEnabled(),
            'postalShippingCost' => $config->getPostalShippingCost(),
        ]);
    }

    // ── Helpers ────────────────────────────────────────────────────────────────

    #[Route('/{id}/mark-shipped', name: 'admin_vouchers_mark_shipped', methods: ['PATCH'])]
    public function markShipped(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        $voucher = $this->repo->findByIdAndTenant(Uuid::fromString($id), $tenant);
        if ($voucher === null) {
            return $this->json(['error' => 'Gutschein nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $voucher->setDeliveryMethod('post_shipped');
        $this->repo->save($voucher);

        return $this->json($this->serializeVoucher($voucher));
    }

    private function serializeVoucher(Voucher $v): array
    {
        return [
            'id'              => $v->getId()->toRfc4122(),
            'code'            => $v->getCode(),
            'amount'          => $v->getAmount(),
            'remainingAmount' => $v->getRemainingAmount(),
            'buyerName'       => $v->getBuyerName(),
            'buyerEmail'      => $v->getBuyerEmail() ?? '',
            'recipientName'   => $v->getRecipientName(),
            'recipientEmail'  => $v->getRecipientEmail() ?? '',
            'message'         => $v->getMessage() ?? '',
            'status'          => $v->getStatus(),
            'deliveryMethod'  => $v->getDeliveryMethod(),
            'postalAddress'   => $v->getPostalAddress(),
            'expiresAt'       => $v->getExpiresAt()->format('Y-m-d'),
            'createdAt'       => $v->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'redeemedAt'      => $v->getRedeemedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    private function serializeImage(VoucherImage $i): array
    {
        return [
            'id'     => $i->getId()->toRfc4122(),
            'name'   => $i->getName(),
            'url'    => $i->getUrl(),
            'active' => $i->isActive(),
        ];
    }

    private function generateUniqueCode(): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $rand = fn() => $chars[random_int(0, strlen($chars) - 1)];
            $code = sprintf('SALY-%s%s%s%s-%s%s%s%s',
                $rand(), $rand(), $rand(), $rand(),
                $rand(), $rand(), $rand(), $rand(),
            );
        } while ($this->repo->codeExistsAnywhere($code));

        return $code;
    }
}
