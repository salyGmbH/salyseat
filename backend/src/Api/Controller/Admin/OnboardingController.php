<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Module\Dashboard\Application\Query\OnboardingStatusHandler;
use App\Module\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Einrichtungs-Checkliste auf dem Dashboard (neue Kunden).
 *
 * GET   /api/v1/admin/onboarding  → Stand der Schritte
 * PATCH /api/v1/admin/onboarding  → { dismissed?: bool, widgetEmbedded?: bool }
 */
#[Route('/onboarding')]
class OnboardingController extends AbstractController
{
    public function __construct(
        private readonly OnboardingStatusHandler $status,
        private readonly EntityManagerInterface  $em,
    ) {}

    #[Route('', name: 'admin_onboarding_get', methods: ['GET'])]
    public function get(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant.'], Response::HTTP_FORBIDDEN);
        }

        $status = ($this->status)($tenant);

        // Einmalig merken, dass die Checkliste unvollständig angezeigt wurde
        // (Voraussetzung für den späteren Glückwunsch, s. OnboardingStatusHandler).
        if (!$status['complete'] && !$status['seenIncomplete']) {
            $ui = $tenant->getUiSettings() ?? [];
            $ui['onboarding'] = [...(is_array($ui['onboarding'] ?? null) ? $ui['onboarding'] : []), 'seenIncomplete' => true];
            $tenant->setUiSettings($ui);
            $this->em->flush();
            $status['seenIncomplete'] = true;
        }

        return $this->json($status);
    }

    #[Route('', name: 'admin_onboarding_update', methods: ['PATCH'])]
    public function update(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant.'], Response::HTTP_FORBIDDEN);
        }

        $data  = json_decode($request->getContent(), true);
        $data  = is_array($data) ? $data : [];
        $ui    = $tenant->getUiSettings() ?? [];
        $state = is_array($ui['onboarding'] ?? null) ? $ui['onboarding'] : [];

        // Nur diese beiden Schalter — alles andere wird aus den Daten abgeleitet.
        foreach (['dismissed', 'widgetEmbedded'] as $key) {
            if (array_key_exists($key, $data)) {
                $state[$key] = (bool) $data[$key];
            }
        }
        $ui['onboarding'] = $state;
        $tenant->setUiSettings($ui);
        $this->em->flush();

        return $this->json(($this->status)($tenant));
    }
}
