<?php

declare(strict_types=1);

namespace App\Api\Controller\Widget;

use App\Module\Tenant\Application\TenantEntitlements;
use App\Api\Security\PublicRateLimitSubscriber;
use App\Module\Payment\Domain\Gateway\PaymentGatewayInterface;
use App\Module\Tenant\Infrastructure\Persistence\DoctrineTenantRepository;
use App\Module\Voucher\Application\VoucherEmailNotifier;
use App\Module\Voucher\Domain\Entity\Voucher;
use App\Module\Voucher\Domain\Service\VoucherPurchaseValidator;
use App\Module\Voucher\Infrastructure\Persistence\DoctrineVoucherConfigRepository;
use App\Module\Voucher\Infrastructure\Persistence\DoctrineVoucherImageRepository;
use App\Module\Voucher\Infrastructure\Persistence\DoctrineVoucherRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/vouchers')]
class VoucherController extends AbstractController
{
    private const CURRENCY = 'eur';

    public function __construct(
        private readonly DoctrineTenantRepository        $tenants,
        private readonly DoctrineVoucherRepository       $repo,
        private readonly DoctrineVoucherImageRepository  $imageRepo,
        private readonly DoctrineVoucherConfigRepository $configRepo,
        private readonly PaymentGatewayInterface         $payment,
        private readonly EntityManagerInterface          $em,
        private readonly VoucherEmailNotifier            $notifier,
        private readonly VoucherPurchaseValidator        $purchaseValidator,
        private readonly RateLimiterFactory              $widgetVoucherBuyerLimiter,
        private readonly TenantEntitlements              $entitlements,
    ) {}

    /**
     * GET /api/v1/widget/vouchers/config/{key}
     * Gibt Design-Einstellungen + Restaurantname zurück — kein Auth nötig.
     */
    #[Route('/config/{key}', name: 'widget_voucher_config', methods: ['GET'])]
    public function config(string $key): JsonResponse
    {
        $tenant = $this->tenants->findByPublicKey($key);

        if ($tenant === null || !$tenant->isActive()) {
            return $this->json(['error' => 'Restaurant nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        // Gutscheine sind ein gebuchtes Add-on — auch der öffentliche Kauf-Weg prüft das,
        // sonst könnte ein Restaurant ohne Add-on über das Widget Gutscheine verkaufen.
        $this->entitlements->assertAddon($tenant, 'vouchers');

        $uiSettings    = $tenant->getUiSettings() ?? [];
        $voucherConfig = $this->configRepo->findOrCreateByTenant($tenant);

        return $this->json([
            'restaurantName'       => $tenant->getName(),
            'gutscheinDesign'      => $uiSettings['gutscheinDesign'] ?? null,
            'stripePublishableKey' => $uiSettings['stripeSettings']['publishableKey'] ?? null,
            'postalEnabled'        => $voucherConfig->isPostalEnabled(),
            'postalShippingCost'   => $voucherConfig->getPostalShippingCost(),
        ]);
    }

    /**
     * GET /api/v1/widget/vouchers/images?key=...
     * Gibt aktive Gutschein-Design-Bilder zurück — kein Auth nötig.
     */
    #[Route('/images', name: 'widget_voucher_images', methods: ['GET'])]
    public function images(Request $request): JsonResponse
    {
        $key    = $request->query->get('key', '');
        $tenant = $this->tenants->findByPublicKey($key);

        if ($tenant === null || !$tenant->isActive()) {
            return $this->json([], Response::HTTP_OK);
        }

        $this->entitlements->assertAddon($tenant, 'vouchers');

        $images = $this->imageRepo->findByTenant($tenant);

        return $this->json(array_values(array_filter(
            array_map(fn ($i) => $i->isActive() ? [
                'id'     => $i->getId()->toRfc4122(),
                'name'   => $i->getName(),
                'url'    => $i->getUrl(),
                'active' => $i->isActive(),
            ] : null, $images),
        )));
    }

    /**
     * POST /api/v1/widget/vouchers/purchase?key=...
     * Legt den Gutschein an — kein Auth nötig.
     *
     * WICHTIG (Sicherheits-Fix): Ist für den Tenant Stripe konfiguriert, wird der
     * Gutschein hier NUR als 'pending_payment' angelegt und ist damit weder
     * einlösbar noch in der Admin-Übersicht sichtbar. Erst der signaturgeprüfte
     * Stripe-Webhook (StripeWebhookController::handleSucceeded) schaltet ihn nach
     * tatsächlich bestätigter Zahlung auf 'active'. Vorher wurde der Gutschein
     * hier direkt aktiv angelegt — ohne jede Prüfung, ob/wieviel bezahlt wurde,
     * was das Erzeugen beliebig hoher, sofort einlösbarer Gutscheine ganz ohne
     * Zahlung erlaubte. Ist kein Stripe konfiguriert (Tenant kassiert offline),
     * bleibt der Gutschein wie bisher sofort aktiv.
     */
    #[Route('/purchase', name: 'widget_voucher_purchase', methods: ['POST'])]
    public function purchase(Request $request): JsonResponse
    {
        $key    = $request->query->get('key', '');
        $tenant = $this->tenants->findByPublicKey($key);

        if ($tenant === null || !$tenant->isActive()) {
            return $this->json(['error' => 'Restaurant nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        // Gutscheine sind ein gebuchtes Add-on — auch der öffentliche Kauf-Weg prüft das,
        // sonst könnte ein Restaurant ohne Add-on über das Widget Gutscheine verkaufen.
        $this->entitlements->assertAddon($tenant, 'vouchers');

        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return $this->json(['error' => 'Ungültige Anfrage.'], Response::HTTP_BAD_REQUEST);
        }

        // Eingaben serverseitig begrenzen (Betrag, Längen, E-Mail-Format) — der
        // Endpunkt ist anonym und löst Mails aus, siehe VoucherPurchaseValidator.
        try {
            $input = $this->purchaseValidator->validate($data);
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Zusätzlich pro Käufer-E-Mail und Restaurant begrenzen: die IP-Grenze
        // (PublicRateLimitSubscriber) allein lässt sich mit wechselnden IPs umgehen,
        // und die Mail an eine fremde Adresse ist genau der Missbrauchsfall.
        $buyerLimit = $this->widgetVoucherBuyerLimiter
            ->create($tenant->getId()->toRfc4122() . '|' . mb_strtolower($input['buyerEmail']))
            ->consume();
        if (!$buyerLimit->isAccepted()) {
            return PublicRateLimitSubscriber::tooManyRequests($buyerLimit->getRetryAfter());
        }

        $amount        = $input['amount'];
        $recipientName = $input['recipientName'];
        $buyerName     = $input['buyerName'];
        $buyerEmail    = $input['buyerEmail'];

        $expiresAt = new \DateTimeImmutable('+3 years');
        $code      = $this->generateUniqueCode();

        $deliveryMethod = in_array($data['deliveryMethod'] ?? '', ['email', 'post'], true)
            ? $data['deliveryMethod']
            : 'email';

        $emailTo = is_array($data['emailTo'] ?? null)
            ? array_values(array_intersect($data['emailTo'], ['recipient', 'buyer']))
            : ['recipient'];

        $voucher = new Voucher($tenant, $code, $amount, $buyerName, $recipientName, $expiresAt);
        $voucher->setBuyerEmail($buyerEmail);
        $voucher->setRecipientEmail($input['recipientEmail']);
        $voucher->setMessage($input['message']);
        $voucher->setDeliveryMethod($deliveryMethod);
        $voucher->setNotifyEmailTo($emailTo);

        if ($deliveryMethod === 'post' && isset($data['postalAddress']) && is_array($data['postalAddress'])) {
            $addr = $data['postalAddress'];
            // Länge begrenzen — die Felder landen unbegrenzt in einer JSON-Spalte
            // und später in Versand-/Admin-Ansichten.
            $field = static fn (string $key, string $default = ''): string
                => mb_substr(trim((string) ($addr[$key] ?? $default)), 0, 255);

            $voucher->setPostalAddress([
                'name'    => $field('name'),
                'street'  => $field('street'),
                'zip'     => $field('zip'),
                'city'    => $field('city'),
                'country' => $field('country', 'Deutschland'),
            ]);
        }

        $stripeKey = $tenant->getUiSettings()['stripeSettings']['publishableKey'] ?? null;

        if ($stripeKey === null) {
            // Kein Stripe verbunden — Tenant kassiert offline, Gutschein ist sofort gültig.
            $this->em->persist($voucher);
            $this->em->flush();
            $this->notifier->notify($voucher, $tenant);

            return $this->json([
                'requiresPayment' => false,
                'code'            => $voucher->getCode(),
                'amount'          => $voucher->getAmount(),
                'recipientName'   => $voucher->getRecipientName(),
                'expiresAt'       => $voucher->getExpiresAt()->format('Y-m-d'),
                'deliveryMethod'  => $voucher->getDeliveryMethod(),
                'postalAddress'   => $voucher->getPostalAddress(),
            ], Response::HTTP_CREATED);
        }

        // Stripe aktiv: Gutschein zunächst nur als 'pending_payment' anlegen.
        // Aktivierung erfolgt ausschließlich über den Webhook nach bestätigter Zahlung.
        $token = bin2hex(random_bytes(24));
        $voucher->markPendingPayment($token);
        $this->em->persist($voucher);
        $this->em->flush();

        return $this->json([
            'requiresPayment' => true,
            'token'           => $token,
        ], Response::HTTP_CREATED);
    }

    /**
     * POST /api/v1/widget/vouchers/payment-intent?key=...
     * Erstellt einen Stripe PaymentIntent für einen zuvor per /purchase angelegten
     * (noch nicht bezahlten) Gutschein. Der Betrag wird serverseitig aus dem
     * Gutschein + ggf. Versandkosten berechnet — nie aus Client-Angaben — damit
     * niemand einen 1€-PaymentIntent für einen 500€-Gutschein bezahlen kann.
     */
    #[Route('/payment-intent', name: 'widget_voucher_payment_intent', methods: ['POST'])]
    public function paymentIntent(Request $request): JsonResponse
    {
        $key    = $request->query->get('key', '');
        $tenant = $this->tenants->findByPublicKey($key);

        if ($tenant === null || !$tenant->isActive()) {
            return $this->json(['error' => 'Restaurant nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        // Gutscheine sind ein gebuchtes Add-on — auch der öffentliche Kauf-Weg prüft das,
        // sonst könnte ein Restaurant ohne Add-on über das Widget Gutscheine verkaufen.
        $this->entitlements->assertAddon($tenant, 'vouchers');

        $data  = json_decode($request->getContent(), true) ?? [];
        $token = trim((string) ($data['voucher_token'] ?? ''));

        if ($token === '') {
            return $this->json(['error' => 'voucher_token fehlt.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $voucher = $this->repo->findByToken($token);
        if ($voucher === null || $voucher->getTenant()->getId()->equals($tenant->getId()) === false) {
            return $this->json(['error' => 'Gutschein nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }
        if ($voucher->getStatus() !== 'pending_payment') {
            return $this->json(['error' => 'Für diesen Gutschein läuft keine offene Zahlung.'], Response::HTTP_CONFLICT);
        }

        $amountCents = (int) round($voucher->getAmount() * 100);
        if ($voucher->getDeliveryMethod() === 'post') {
            $config = $this->configRepo->findOrCreateByTenant($tenant);
            if ($config->isPostalEnabled() && $config->getPostalShippingCost() !== null) {
                $amountCents += (int) round($config->getPostalShippingCost() * 100);
            }
        }

        if ($amountCents < 50) {
            return $this->json(['error' => 'Betrag zu gering.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $result = $this->payment->createPaymentIntent(
                amountCents: $amountCents,
                currency:    self::CURRENCY,
                description: sprintf('Gutschein — %s', $tenant->getName()),
                metadata:    [
                    'tenant_id'     => $tenant->getId()->toRfc4122(),
                    'type'          => 'voucher',
                    'voucher_token' => $token,
                ],
            );
        } catch (\Throwable) {
            return $this->json(
                ['error' => 'Zahlung konnte nicht initialisiert werden.'],
                Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }

        $voucher->setPaymentIntent($result['intentId']);
        $this->em->flush();

        return $this->json([
            'client_secret' => $result['clientSecret'],
            'amount_cents'  => $amountCents,
            'currency'      => self::CURRENCY,
        ]);
    }

    /**
     * GET /api/v1/widget/vouchers/status/{token}?key=...
     * Wird vom Widget nach Rückkehr vom Stripe-Redirect abgefragt/gepollt: bei
     * 'active' um den Erfolgs-Screen zu zeigen, bei 'pending_payment' um nach
     * einer fehlgeschlagenen Zahlung die Betrags-/Empfängerdaten für einen
     * erneuten Zahlungsversuch anzuzeigen (siehe StripeWebhookController::
     * handleFailed — der Gutschein bleibt bei fehlgeschlagenen Versuchen bewusst
     * bestehen). Der Token ist ein 24-Byte-Zufallswert und nur der eigenen
     * Session bekannt, daher ist die Rückgabe der eigenen Bestelldaten unkritisch.
     */
    #[Route('/status/{token}', name: 'widget_voucher_status', methods: ['GET'])]
    public function status(string $token, Request $request): JsonResponse
    {
        $key    = $request->query->get('key', '');
        $tenant = $this->tenants->findByPublicKey($key);

        if ($tenant === null) {
            return $this->json(['error' => 'Restaurant nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $voucher = $this->repo->findByToken($token);
        if ($voucher === null || !$voucher->getTenant()->getId()->equals($tenant->getId())) {
            return $this->json(['error' => 'Gutschein nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'status'         => $voucher->getStatus(),
            'code'           => $voucher->getStatus() === 'active' ? $voucher->getCode() : null,
            'amount'         => $voucher->getAmount(),
            'recipientName'  => $voucher->getRecipientName(),
            'expiresAt'      => $voucher->getExpiresAt()->format('Y-m-d'),
            'deliveryMethod' => $voucher->getDeliveryMethod(),
            'postalAddress'  => $voucher->getPostalAddress(),
        ]);
    }

    private function generateUniqueCode(): string
    {
        do {
            $part1 = strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
            $part2 = strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));
            $code  = "LYDR-{$part1}-{$part2}";
        } while ($this->repo->codeExistsAnywhere($code));

        return $code;
    }
}
