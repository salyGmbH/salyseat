<?php

declare(strict_types=1);

namespace App\Api\Security;

use App\Api\Security\Attribute\RequiresAddon;
use App\Api\Security\Attribute\RequiresPlanFeature;
use App\Module\Tenant\Application\TenantEntitlements;
use App\Module\Tenant\Domain\Exception\FeatureNotIncludedException;
use App\Module\User\Domain\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Setzt die Abo-Grenzen serverseitig durch:
 *  1. Controller mit #[RequiresAddon] / #[RequiresPlanFeature] → 403, wenn der Tenant des
 *     eingeloggten Nutzers die Funktion nicht hat.
 *  2. FeatureNotIncludedException aus Controllern/Handlern (Widget-Routen, Nachrichten) → 403.
 *
 * Nutzer ohne Tenant (reine Plattform-Admins) werden hier nicht geprüft; ihre Controller
 * lehnen fehlenden Tenant ohnehin selbst ab.
 */
final class EntitlementSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly TenantEntitlements $entitlements,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::CONTROLLER => 'onController',
            KernelEvents::EXCEPTION  => 'onException',
        ];
    }

    public function onController(ControllerEvent $event): void
    {
        $attributes = $event->getAttributes();
        $addons     = $attributes[RequiresAddon::class] ?? [];
        $features   = $attributes[RequiresPlanFeature::class] ?? [];
        if ($addons === [] && $features === []) {
            return;
        }

        $user   = $this->security->getUser();
        $tenant = $user instanceof User ? $user->getTenant() : null;
        if ($tenant === null) {
            return;
        }

        try {
            foreach ($addons as $a) {
                $this->entitlements->assertAddon($tenant, $a->key);
            }
            foreach ($features as $f) {
                $this->entitlements->assertFeature($tenant, $f->feature);
            }
        } catch (FeatureNotIncludedException $e) {
            $event->setController(static fn (): JsonResponse => self::denied($e));
        }
    }

    public function onException(ExceptionEvent $event): void
    {
        $e = $event->getThrowable();
        if ($e instanceof FeatureNotIncludedException) {
            $event->setResponse(self::denied($e));
        }
    }

    public static function denied(FeatureNotIncludedException $e): JsonResponse
    {
        return new JsonResponse(
            [
                'error' => $e->getMessage(),
                'code'  => 'feature_not_included',
                $e->kind === 'addon' ? 'addon' : 'feature' => $e->key,
            ],
            Response::HTTP_FORBIDDEN,
        );
    }
}
