<?php

declare(strict_types=1);

namespace App\Module\Tenant\Application\Menu;

/**
 * Liest Gerichte aus einer vom Restaurant hochgeladenen Speisekarte (PDF).
 * Ergebnis ist nur ein VORSCHLAG — der Inhaber prüft und korrigiert ihn,
 * bevor er gespeichert wird (PreorderMenuController).
 */
interface MenuPdfExtractorInterface
{
    /** Sind die benötigten Werkzeuge auf diesem Server vorhanden? */
    public function isAvailable(): bool;

    /**
     * @param string   $pdfBinary   Rohdaten der PDF
     * @param string[] $allergenKeys Allergen-Schlüssel des Tenants (lokale Erkennung nutzt sie nicht)
     * @return list<array{title: string, dishes: list<array{name: string, description: string, price: string, allergene: list<string>}>}>
     * @throws \DomainException mit endkundentauglicher Meldung (nicht eingerichtet, unlesbar, zu groß …)
     */
    public function extract(string $pdfBinary, array $allergenKeys): array;
}
