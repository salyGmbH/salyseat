<?php

declare(strict_types=1);

namespace App\Module\Tenant\Application\Menu;

use Symfony\Component\Uid\Uuid;

/**
 * Bereinigt eine Gerichteliste für die Essenswünsche — egal ob aus dem
 * PDF-Import (lokale Erkennung) oder vom Inhaber bearbeitet. Ergebnis hat das Format
 * von speisekarteKonfiguration.sections, damit PreorderSelection & Co. sie
 * unverändert verarbeiten.
 *
 *  - Nur bekannte Felder, Längen begrenzt, Mengen begrenzt (gegen Missbrauch / Riesen-JSON).
 *  - IDs bleiben erhalten, wenn gültig — wichtig, damit die Küchen-Übersicht ein
 *    Gericht über mehrere Speicherungen hinweg weiter zusammenzählt. Neue Einträge
 *    (z. B. frisch importiert) bekommen eine neue ID.
 *  - Allergene nur aus der Allergen-Liste des Tenants.
 *  - Gerichte ohne Namen und leere Rubriken fallen weg.
 */
final class PreorderMenuSanitizer
{
    public const MAX_SECTIONS = 50;
    public const MAX_DISHES   = 300;

    /**
     * @param mixed    $sections     Rohdaten: [{id?, title, dishes|gerichte: [{id?, name, description, price, allergene}]}]
     * @param string[] $allergenKeys erlaubte Allergen-Schlüssel
     * @return list<array{id: string, title: string, gerichte: list<array{id: string, name: string, description: string, price: string, allergene: list<string>}>}>
     */
    public static function normalize(mixed $sections, array $allergenKeys): array
    {
        $allowedAllergens = array_flip($allergenKeys);
        $result = [];
        $dishCount = 0;

        foreach (is_array($sections) ? $sections : [] as $section) {
            if (!is_array($section) || count($result) >= self::MAX_SECTIONS) continue;

            $dishes = [];
            // Import liefert "dishes", gespeicherte Listen/Editor nutzen "gerichte".
            foreach ((array) ($section['gerichte'] ?? $section['dishes'] ?? []) as $d) {
                if (!is_array($d) || $dishCount >= self::MAX_DISHES) continue;
                $name = self::text($d['name'] ?? '', 120);
                if ($name === '') continue;

                $allergene = [];
                foreach ((array) ($d['allergene'] ?? []) as $a) {
                    if (is_string($a) && isset($allowedAllergens[$a]) && !in_array($a, $allergene, true)) {
                        $allergene[] = $a;
                    }
                }

                $dishes[] = [
                    'id'          => self::id($d['id'] ?? null),
                    'name'        => $name,
                    'description' => self::text($d['description'] ?? '', 500),
                    'price'       => self::text($d['price'] ?? '', 32),
                    'allergene'   => $allergene,
                ];
                $dishCount++;
            }

            if ($dishes === []) continue;
            $result[] = [
                'id'       => self::id($section['id'] ?? null),
                'title'    => self::text($section['title'] ?? '', 120) ?: 'Speisen',
                'gerichte' => $dishes,
            ];
        }

        return $result;
    }

    private static function text(mixed $v, int $max): string
    {
        $s = is_scalar($v) ? trim(preg_replace('/\s+/u', ' ', (string) $v) ?? '') : '';

        return mb_substr($s, 0, $max);
    }

    /** Gültige IDs (auch die Freitext-IDs des Speisekarten-Editors) behalten, sonst neu. */
    private static function id(mixed $v): string
    {
        return is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $v) === 1
            ? $v
            : Uuid::v4()->toRfc4122();
    }
}
