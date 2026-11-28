<?php

declare(strict_types=1);

namespace App\Api\Controller\Widget;

use App\Module\Reservation\Domain\Entity\Guest;
use App\Module\Reservation\Domain\Service\GuestUnsubscribeTokenSigner;
use App\Module\Reservation\Infrastructure\Persistence\DoctrineGuestRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * Selbstbedienungs-Abmeldung von automatischen Marketing-Mails (§7 Abs. 3 UWG
 * verlangt einen jederzeit kostenfrei nutzbaren Widerspruchsweg). Kein Auth
 * nötig — Absicherung über eine HMAC-Signatur statt Login, s.
 * GuestUnsubscribeTokenSigner.
 */
#[Route('/guests')]
class GuestUnsubscribeController extends AbstractController
{
    public function __construct(
        private readonly DoctrineGuestRepository $repo,
        private readonly EntityManagerInterface $em,
        private readonly GuestUnsubscribeTokenSigner $signer,
    ) {}

    /**
     * POST /api/v1/widget/guests/{id}/unsubscribe?sig=… — Abmeldung.
     * Bewusst ohne separaten Bestätigungs-Schritt/GET-Vorschau: der Klick auf
     * den Mail-Link soll direkt zum Ziel führen, nicht erst zu einer Seite mit
     * einem weiteren Bestätigungs-Button.
     */
    #[Route('/{id}/unsubscribe', name: 'widget_guest_unsubscribe_post', methods: ['POST'])]
    public function unsubscribe(string $id, Request $request): JsonResponse
    {
        $guest = $this->resolveGuest($id, (string) $request->query->get('sig', ''));
        if ($guest === null) {
            return $this->json(['error' => 'Ungültiger Link.'], Response::HTTP_FORBIDDEN);
        }

        $guest->setMarketingOptOut(true);
        $this->em->flush();

        return $this->json(['ok' => true, 'guestName' => $guest->getName()]);
    }

    private function resolveGuest(string $id, string $signature): ?Guest
    {
        if ($signature === '' || !$this->signer->verify($id, $signature)) {
            return null;
        }

        try {
            $uuid = Uuid::fromString($id);
        } catch (\Throwable) {
            return null;
        }

        return $this->repo->findById($uuid);
    }
}