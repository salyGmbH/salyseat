<?php

declare(strict_types=1);

namespace App\Api\Security;

use App\Api\Security\Attribute\RequiresStaffPermission;
use App\Module\Staff\Application\Permission\PermissionDenied;
use App\Module\Staff\Application\Permission\StaffPermissionGuard;
use App\Module\User\Domain\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Setzt #[RequiresStaffPermission] serverseitig durch — wie EntitlementSubscriber
 * für Add-ons. Läuft nach der Authentifizierung (Controller-Event), d. h. der
 * Tenant des eingeloggten Kontos steht fest; geprüft wird zusätzlich die
 * Person hinter der Mitarbeiter-ID.
 */
final class StaffPermissionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly StaffPermissionGuard $guard,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => 'onController'];
    }

    public function onController(ControllerEvent $event): void
    {
        $required = $event->getAttributes()[RequiresStaffPermission::class] ?? [];
        if ($required === []) {
            return;
        }

        $user   = $this->security->getUser();
        $tenant = $user instanceof User ? $user->getTenant() : null;
        if ($tenant === null) {
            return; // Controller lehnt fehlenden Tenant selbst ab
        }

        try {
            $number = StaffPermissionGuard::numberFromRequest($event->getRequest());
            foreach ($required as $r) {
                // Tenant hat die Mitarbeiter-ID für Einstellungen abgeschaltet.
                if ($this->guard->isWaived($tenant, $r->permission)) {
                    continue;
                }
                $this->guard->require($tenant, $number, $r->permission);
            }
        } catch (PermissionDenied $e) {
            $message = $e->getMessage();
            $event->setController(static fn (): JsonResponse => new JsonResponse(
                ['error' => $message, 'code' => 'permission_denied'],
                Response::HTTP_FORBIDDEN,
            ));
        }
    }
}
