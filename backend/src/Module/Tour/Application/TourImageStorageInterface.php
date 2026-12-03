<?php

declare(strict_types=1);

namespace App\Module\Tour\Application;

use App\Module\Tenant\Domain\Entity\Tenant;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Ablage der Rundgang-Bilder (Infrastruktur: lokales Dateisystem unter public/uploads/tours). */
interface TourImageStorageInterface
{
    /**
     * Prüft und speichert ein 360°-Panorama (equirectangular, Seitenverhältnis 2:1).
     *
     * @throws \DomainException mit endkundentauglicher Meldung
     * @return string öffentliche URL (/uploads/tours/…)
     */
    public function storePanorama(Tenant $tenant, UploadedFile $file): string;

    /** @throws \DomainException */
    public function storePreview(Tenant $tenant, UploadedFile $file): string;

    /** Entfernt eine zuvor gespeicherte Datei; fremde/ungültige Pfade werden ignoriert. */
    public function delete(Tenant $tenant, string $url): void;
}
