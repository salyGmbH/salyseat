<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Module\Announcement\Domain\Entity\Announcement;
use App\Module\Announcement\Domain\Repository\AnnouncementRepositoryInterface;
use App\Module\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * "What's new" im Kunden-Dashboard: veröffentlichte Einträge, die der
 * eingeloggte User noch nicht als gelesen markiert hat — nur für aktive Kunden.
 */
#[Route('/announcements')]
class AnnouncementsController extends AbstractController
{
    public function __construct(
        private readonly AnnouncementRepositoryInterface $announcements,
    ) {}

    /**
     * GET /api/v1/admin/announcements          → ungelesene (Dashboard-Bereich)
     * GET /api/v1/admin/announcements?all=1    → Archiv: alle veröffentlichten inkl. gelesener ("read")
     */
    #[Route('', name: 'admin_announcements_list', methods: ['GET'])]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null || !$tenant->isActive()) {
            return $this->json([]);
        }

        if ($request->query->getBoolean('all')) {
            return $this->json(array_map(
                static fn (array $row) => self::serialize($row['announcement']) + ['read' => $row['read']],
                $this->announcements->findPublishedWithReadState($user),
            ));
        }

        return $this->json(array_map(
            static fn (Announcement $a) => self::serialize($a) + ['read' => false],
            $this->announcements->findVisibleFor($user),
        ));
    }

    private static function serialize(Announcement $a): array
    {
        return [
            'id'          => $a->getId()->toRfc4122(),
            'title'       => $a->getTitle(),
            'body'        => $a->getBody(),
            'category'    => $a->getCategory(),
            'images'      => $a->getImages(),
            'publishedAt' => $a->getPublishedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    #[Route('/{id}/dismiss', name: 'admin_announcements_dismiss', methods: ['POST'])]
    public function dismiss(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $a = Uuid::isValid($id) ? $this->announcements->findById(Uuid::fromString($id)) : null;
        // Entwürfe sind für Kunden nicht sichtbar → wie "nicht gefunden" behandeln.
        if ($a === null || !$a->isPublished()) {
            return $this->json(['error' => 'Eintrag nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }
        $this->announcements->dismiss($a, $user);

        return $this->json(['ok' => true]);
    }

    /** Gelesen-Markierung zurücknehmen → Eintrag erscheint wieder im Dashboard. */
    #[Route('/{id}/dismiss', name: 'admin_announcements_undismiss', methods: ['DELETE'])]
    public function undismiss(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $a = Uuid::isValid($id) ? $this->announcements->findById(Uuid::fromString($id)) : null;
        if ($a === null || !$a->isPublished()) {
            return $this->json(['error' => 'Eintrag nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }
        $this->announcements->undismiss($a, $user);

        return $this->json(['ok' => true]);
    }
}
