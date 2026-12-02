<?php

declare(strict_types=1);

namespace App\Module\Payment\Infrastructure\Stripe;

use App\Module\Payment\Domain\Gateway\PaymentGatewayInterface;
use Stripe\StripeClient;
use Stripe\Webhook;

final class StripeGateway implements PaymentGatewayInterface
{
    private readonly StripeClient $client;

    public function __construct(
        private readonly string $stripeSecretKey,
        private readonly string $stripeWebhookSecret,
    ) {
        $this->client = new StripeClient($stripeSecretKey);
    }

    public function createPaymentIntent(
        int    $amountCents,
        string $currency,
        string $description,
        array  $metadata = [],
        bool   $captureImmediately = true,
    ): array {
        $params = [
            'amount'      => $amountCents,
            'currency'    => $currency,
            'description' => $description,
            'metadata'    => $metadata,
        ];

        if ($captureImmediately) {
            // Alle im Stripe-Dashboard aktivierten Methoden (Karte, PayPal, …)
            // allow_redirects: 'always' ist nötig damit Redirect-Methoden (PayPal etc.) erscheinen
            $params['automatic_payment_methods'] = [
                'enabled'         => true,
                'allow_redirects' => 'always',
            ];
        } else {
            // No-Show-Schutz: nur Karte, PayPal unterstützt kein manuelles Capture
            $params['payment_method_types'] = ['card'];
            $params['capture_method']       = 'manual';
        }
        $intent = $this->client->paymentIntents->create($params);

        return [
            'intentId'     => $intent->id,
            'clientSecret' => $intent->client_secret,
        ];
    }

    public function retrievePaymentIntentStatus(string $intentId): string
    {
        return $this->client->paymentIntents->retrieve($intentId)->status;
    }

    public function retrievePaymentIntent(string $intentId): array
    {
        $intent = $this->client->paymentIntents->retrieve($intentId);

        return [
            'status'        => (string) $intent->status,
            'clientSecret'  => $intent->client_secret,
            'amountCents'   => (int) $intent->amount,
            'captureMethod' => (string) $intent->capture_method,
        ];
    }

    public function capturePayment(string $intentId): void
    {
        $this->client->paymentIntents->capture($intentId);
    }

    public function releasePayment(string $intentId): void
    {
        $this->client->paymentIntents->cancel($intentId);
    }

    public function constructWebhookEvent(string $payload, string $sigHeader): object
    {
        return Webhook::constructEvent($payload, $sigHeader, $this->stripeWebhookSecret);
    }
}
