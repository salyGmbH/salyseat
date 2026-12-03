<?php

declare(strict_types=1);

namespace App\Module\Tenant\Application\Menu;

/**
 * Welche Gerichte stehen für die Essenswünsche zur Auswahl?
 *
 *  - 'editor'        → Speisekarte aus dem eigenen Speisekarten-Editor
 *                      (uiSettings.speisekarteKonfiguration.sections) — bisheriges Verhalten
 *  - 'eigene_liste'  → separat gepflegte Gerichteliste, z. B. per PDF-Import
 *                      (uiSettings.essenswuenscheKarte.sections)
 *
 * Beide haben dieselbe Struktur (Rubriken mit `gerichte`), damit Widget,
 * Buchungsprüfung (PreorderSelection) und Küchen-Übersicht unverändert bleiben.
 * EINZIGE Stelle, die entscheidet — Widget-Config, Handler und Controller
 * fragen hier, sonst könnten sie unterschiedliche Listen verwenden.
 */
final class PreorderMenuSource
{
    public const SOURCE_EDITOR = 'editor';
    public const SOURCE_LIST   = 'eigene_liste';

    public static function source(array $uiSettings): string
    {
        return ($uiSettings['widgetFunctional']['essenswuenscheQuelle'] ?? self::SOURCE_EDITOR) === self::SOURCE_LIST
            ? self::SOURCE_LIST
            : self::SOURCE_EDITOR;
    }

    /** @return array Rubriken im Format speisekarteKonfiguration.sections */
    public static function sections(array $uiSettings): array
    {
        $sections = self::source($uiSettings) === self::SOURCE_LIST
            ? ($uiSettings['essenswuenscheKarte']['sections'] ?? [])
            : ($uiSettings['speisekarteKonfiguration']['sections'] ?? []);

        return is_array($sections) ? $sections : [];
    }
}
