<?php

declare(strict_types=1);

namespace App\Api\Security;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Begrenzt die Häufigkeit von Anfragen an öffentliche, schreibende Endpunkte
 * pro Client-IP (Buchung, Warteliste, Gutschein-Kauf, PaymentIntents, Login).
 *
 * Vorher gab es keinerlei Begrenzung: jeder konnte beliebig viele Reservierungen
 * anlegen (Tische blockieren), Mails an fremde Adressen auslösen (Gutschein-
 * Kauf) oder Passwörter durchprobieren. Der Schutz greift VOR dem Controller,
 * damit die Controller unverändert bleiben und der Mechanismus an einer Stelle
 * sichtbar ist.
 *
 * Zusätzlich gibt es feinere Limits im Controller, wo sie den Request-Inhalt
 * brauchen (Login pro E-Mail, Gutschein pro Käufer-E-Mail).
 */
final class PublicRateLimitSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly RateLimiterFactory $loginIpLimiter,
        private readonly RateLimiterFactory $widgetBookingLimiter,
        private readonly RateLimiterFactory $widgetVoucherPurchaseLimiter,
        private readonly RateLimiterFactory $widgetPaymentIntentLimiter,
    ) {}

    public static function getSubscribedEvents(): array
    {
        // Nach dem RouterListener (Priorität 32), damit '_route' bekannt ist.
        return [KernelEvents::REQUEST => ['onRequest', 20]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $limiter = match ($request->attributes->get('_route')) {
            'auth_login'                    => $this->loginIpLimiter,
            'widget_reservation_create',
            'widget_waitlist_join'          => $this->widgetBookingLimiter,
            'widget_voucher_purchase'       => $this->widgetVoucherPurchaseLimiter,
            'widget_voucher_payment_intent',
            'widget_payment_intent_create'  => $this->widgetPaymentIntentLimiter,
            default                         => null,
        };

        if ($limiter === null) {
            return;
        }

        $limit = $limiter->create($request->getClientIp() ?? 'unknown')->consume();
        if ($limit->isAccepted()) {
            return;
        }

        $event->setResponse(self::tooManyRequests($limit->getRetryAfter()));
    }

    public static function tooManyRequests(\DateTimeInterface $retryAfter): JsonResponse
    {
        $seconds = max(1, $retryAfter->getTimestamp() - time());

        return new JsonResponse(
            ['error' => 'Zu viele Anfragen. Bitte versuche es in einigen Minuten erneut.'],
            Response::HTTP_TOO_MANY_REQUESTS,
            ['Retry-After' => (string) $seconds],
        );
    }
}
