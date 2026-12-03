<?php

declare(strict_types=1);

namespace App\Module\Tour\Infrastructure\Storage;

use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Tour\Application\TourImageStorageInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Speichert Rundgang-Bilder unter public/uploads/tours/<tenantId>/<zufall>.<ext>.
 *
 * Bewusst KEINE serverseitige Bildbearbeitung (der PHP-Container hat weder GD
 * noch Imagick): das Admin-UI verkleinert das Panorama vor dem Upload im
 * Browser (Canvas) und erzeugt dabei auch die Vorschau. Nebeneffekt: EXIF-Daten
 * inkl. GPS-Position der Kamera werden dabei verworfen. Hier wird trotzdem alles
 * hart geprüft — der Endpunkt ist auch ohne unser UI aufrufbar.
 */
final class LocalTourImageStorage implements TourImageStorageInterface
{
    private const TYPES = ['image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    private const PANORAMA_MAX_BYTES = 20 * 1024 * 1024;
    private const PANORAMA_MIN_WIDTH = 2000;
    private const PANORAMA_MAX_WIDTH = 12000;
    /** Equirectangular = 2:1. Kleine Abweichungen (Kamera-Export, Rundung) tolerieren. */
    private const RATIO_TOLERANCE    = 0.03;

    private const PREVIEW_MAX_BYTES  = 512 * 1024;
    private const PREVIEW_MAX_EDGE   = 1200;

    public function __construct(private readonly string $uploadsDir) {}

    public function storePanorama(Tenant $tenant, UploadedFile $file): string
    {
        [$ext, $w, $h] = $this->inspect($file, self::PANORAMA_MAX_BYTES, 'Das Panorama darf maximal 20 MB groß sein.');

        if ($w < self::PANORAMA_MIN_WIDTH) {
            throw new \DomainException(sprintf('Das Panorama ist zu klein (mindestens %d Pixel breit).', self::PANORAMA_MIN_WIDTH));
        }
        if ($w > self::PANORAMA_MAX_WIDTH) {
            throw new \DomainException(sprintf('Das Panorama ist zu groß (maximal %d Pixel breit).', self::PANORAMA_MAX_WIDTH));
        }
        if (abs($w / $h - 2.0) > 2.0 * self::RATIO_TOLERANCE) {
            throw new \DomainException('Das ist kein 360°-Foto: Ein Rundum-Panorama ist doppelt so breit wie hoch (2:1). Bitte das Foto direkt aus der 360°-Kamera-App exportieren.');
        }

        return $this->move($tenant, $file, $ext);
    }

    public function storePreview(Tenant $tenant, UploadedFile $file): string
    {
        [$ext, $w, $h] = $this->inspect($file, self::PREVIEW_MAX_BYTES, 'Die Vorschau ist zu groß.');
        if ($w > self::PREVIEW_MAX_EDGE || $h > self::PREVIEW_MAX_EDGE) {
            throw new \DomainException('Die Vorschau ist zu groß.');
        }

        return $this->move($tenant, $file, $ext);
    }

    public function delete(Tenant $tenant, string $url): void
    {
        $prefix = '/uploads/tours/' . $tenant->getId()->toRfc4122() . '/';
        if (!str_starts_with($url, $prefix) || !preg_match('#^[a-f0-9]{32}\.(?:jpg|webp)$#', substr($url, strlen($prefix)))) {
            return;
        }
        $path = $this->tenantDir($tenant) . '/' . substr($url, strlen($prefix));
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /** @return array{0: string, 1: int, 2: int} [Endung, Breite, Höhe] */
    private function inspect(UploadedFile $file, int $maxBytes, string $tooLargeMessage): array
    {
        if (!$file->isValid()) {
            throw new \DomainException('Die Datei konnte nicht hochgeladen werden.');
        }
        if ($file->getSize() > $maxBytes) {
            throw new \DomainException($tooLargeMessage);
        }
        // Typ am Inhalt erkennen, nicht an Endung/Browser-Angabe.
        $ext  = self::TYPES[$file->getMimeType() ?? ''] ?? null;
        $size = @getimagesize($file->getPathname());
        if ($ext === null || $size === false || $size[0] < 1 || $size[1] < 1) {
            throw new \DomainException('Nur JPEG- und WebP-Bilder sind erlaubt.');
        }

        return [$ext, (int) $size[0], (int) $size[1]];
    }

    private function move(Tenant $tenant, UploadedFile $file, string $ext): string
    {
        $dir = $this->tenantDir($tenant);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $filename = bin2hex(random_bytes(16)) . '.' . $ext;
        $file->move($dir, $filename);

        return '/uploads/tours/' . $tenant->getId()->toRfc4122() . '/' . $filename;
    }

    private function tenantDir(Tenant $tenant): string
    {
        return $this->uploadsDir . '/tours/' . $tenant->getId()->toRfc4122();
    }
}
