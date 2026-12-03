<?php

declare(strict_types=1);

namespace App\Api\Controller\SuperAdmin;

use App\Module\Announcement\Domain\Entity\Announcement;
use App\Module\Announcement\Domain\Repository\AnnouncementRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

/**
 * "What's new" verwalten (Superadmin). Zugriff: ROLE_PLATFORM_ADMIN über
 * security.yaml (^/api/v1/superadmin).
 */
#[Route('/superadmin/announcements')]
class AnnouncementsController extends AbstractController
{
    private const MAX_IMAGE_BYTES = 5 * 1024 * 1024;
    private const MAX_IMAGE_EDGE  = 8000;   // Pixel — schützt vor "Decompression Bombs"
    private const IMAGE_TYPES     = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    public function __construct(
        private readonly AnnouncementRepositoryInterface $announcements,
        private readonly string $uploadsDir,
    ) {}

    /**
     * POST /api/v1/superadmin/announcements/images (multipart, Feld "image")
     * Lädt ein Bild hoch und gibt die URL zurück — zugeordnet wird es erst beim
     * Speichern der Neuigkeit (Feld "images").
     */
    #[Route('/images', name: 'superadmin_announcements_image', methods: ['POST'])]
    public function uploadImage(Request $request): JsonResponse
    {
        $file = $request->files->get('image');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            return $this->json(['error' => 'Keine Datei übermittelt.'], Response::HTTP_BAD_REQUEST);
        }
        if ($file->getSize() > self::MAX_IMAGE_BYTES) {
            return $this->json(['error' => 'Bild darf maximal 5 MB groß sein.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        // Typ am Inhalt erkennen (nicht an Endung/Browser-Angabe). SVG bewusst nicht
        // erlaubt — kann Skripte enthalten und wird im Kunden-Dashboard angezeigt.
        $mime = $file->getMimeType() ?? '';
        $ext  = self::IMAGE_TYPES[$mime] ?? null;
        $size = @getimagesize($file->getPathname());
        if ($ext === null || $size === false) {
            return $this->json(['error' => 'Nur JPEG, PNG, WebP und GIF sind erlaubt.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($size[0] > self::MAX_IMAGE_EDGE || $size[1] > self::MAX_IMAGE_EDGE) {
            return $this->json(['error' => 'Bild ist zu groß (max. 8000 × 8000 Pixel).'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $dir = $this->uploadsDir . '/announcements';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $filename = bin2hex(random_bytes(16)) . '.' . $ext;
        $file->move($dir, $filename);

        return $this->json(['url' => '/uploads/announcements/' . $filename], Response::HTTP_CREATED);
    }

    #[Route('', name: 'superadmin_announcements_list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return $this->json(array_map(self::serialize(...), $this->announcements->findAllForManagement()));
    }

    #[Route('', name: 'superadmin_announcements_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true) ?? [];
        try {
            $a = new Announcement(
                (string) ($data['title'] ?? ''),
                (string) ($data['body'] ?? ''),
                (string) ($data['category'] ?? 'feature'),
            );
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        try {
            $a->setImages((array) ($data['images'] ?? []));
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!empty($data['published'])) {
            $a->publish();
        }
        $this->announcements->save($a);

        return $this->json(self::serialize($a), Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'superadmin_announcements_update', methods: ['PATCH'])]
    public function update(string $id, Request $request): JsonResponse
    {
        $a = Uuid::isValid($id) ? $this->announcements->findById(Uuid::fromString($id)) : null;
        if ($a === null) {
            return $this->json(['error' => 'Eintrag nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $imagesBefore = $a->getImages();
        try {
            $a->edit(
                (string) ($data['title'] ?? $a->getTitle()),
                (string) ($data['body'] ?? $a->getBody()),
                (string) ($data['category'] ?? $a->getCategory()),
            );
            if (array_key_exists('images', $data)) {
                $a->setImages((array) $data['images']);
            }
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (array_key_exists('published', $data)) {
            $data['published'] ? $a->publish() : $a->unpublish();
        }
        $this->announcements->save($a);

        // Entfernte Bilder erst NACH erfolgreichem Speichern löschen.
        $this->deleteImageFiles(array_diff($imagesBefore, $a->getImages()));

        return $this->json(self::serialize($a));
    }

    #[Route('/{id}', name: 'superadmin_announcements_delete', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        $a = Uuid::isValid($id) ? $this->announcements->findById(Uuid::fromString($id)) : null;
        if ($a === null) {
            return $this->json(['error' => 'Eintrag nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }
        $images = $a->getImages();
        $this->announcements->delete($a);
        $this->deleteImageFiles($images);

        return $this->json(['ok' => true]);
    }

    /** Löscht nur Dateien, die sicher im Neuigkeiten-Ordner liegen (Muster + realpath-Prüfung). */
    private function deleteImageFiles(array $urls): void
    {
        $base = realpath($this->uploadsDir . '/announcements');
        if ($base === false) {
            return;
        }
        foreach ($urls as $url) {
            if (!is_string($url) || preg_match(Announcement::IMAGE_URL_PATTERN, $url) !== 1) {
                continue;
            }
            $path = realpath($this->uploadsDir . substr($url, strlen('/uploads')));
            if ($path !== false && str_starts_with($path, $base . DIRECTORY_SEPARATOR)) {
                @unlink($path);
            }
        }
    }

    public static function serialize(Announcement $a): array
    {
        return [
            'id'          => $a->getId()->toRfc4122(),
            'title'       => $a->getTitle(),
            'body'        => $a->getBody(),
            'category'    => $a->getCategory(),
            'images'      => $a->getImages(),
            'published'   => $a->isPublished(),
            'publishedAt' => $a->getPublishedAt()?->format(\DateTimeInterface::ATOM),
            'createdAt'   => $a->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'updatedAt'   => $a->getUpdatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
