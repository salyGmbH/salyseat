<?php

declare(strict_types=1);

namespace App\Module\Tenant\Application\Audit;

/**
 * Audit-Diff für die Packages (liegen als Liste in tenant.uiSettings.packages).
 *
 * Packages werden per ID verglichen, nicht per Position — die Seite speichert
 * immer die komplette Liste, und eine reine Umsortierung ist keine Änderung.
 * Ergebnis im gleichen {from, to}-Format wie alle anderen Audit-Einträge:
 *   added   → {from: null, to: ["Menü A", …]}
 *   removed → {from: ["Event B", …], to: null}
 *   changed → {from: null, to: ["Menü A: Preis 39 € → 45 €, aktiv → inaktiv", …]}
 */
final class PackagesAuditDiff
{
    private const FIELD_LABELS = [
        'name'           => 'Name',
        'description'    => 'Beschreibung',
        'category'       => 'Kategorie',
        'pricePerPerson' => 'Preis',
        'minPeople'      => 'Min. Personen',
        'maxPeople'      => 'Max. Personen',
        'durationHours'  => 'Dauer',
        'includes'       => 'Inklusive',
        'image'          => 'Bild',
        'active'         => 'Status',
        'totalQuantity'  => 'Kontingent',
        'validFrom'      => 'Gültig ab',
        'validTo'        => 'Gültig bis',
    ];

    /** Felder, bei denen der Wert selbst aussagekräftig ist (sonst nur "Beschreibung geändert"). */
    private const SHOW_VALUES = ['pricePerPerson', 'minPeople', 'maxPeople', 'active', 'totalQuantity', 'validFrom', 'validTo', 'category'];

    /**
     * @param mixed $before bisherige uiSettings.packages
     * @param mixed $after  neue uiSettings.packages
     * @return array<string, array{from: mixed, to: mixed}> leer, wenn sich nichts geändert hat
     */
    public static function diff(mixed $before, mixed $after): array
    {
        $old = self::byId($before);
        $new = self::byId($after);

        $added   = array_values(array_map(self::name(...), array_diff_key($new, $old)));
        $removed = array_values(array_map(self::name(...), array_diff_key($old, $new)));

        $changed = [];
        foreach (array_intersect_key($new, $old) as $id => $pkg) {
            $parts = [];
            foreach (self::FIELD_LABELS as $field => $label) {
                $from = $old[$id][$field] ?? null;
                $to   = $pkg[$field] ?? null;
                if ($from == $to) {
                    continue;
                }
                $parts[] = in_array($field, self::SHOW_VALUES, true)
                    ? sprintf('%s %s → %s', $label, self::fmt($field, $from), self::fmt($field, $to))
                    : $label;
            }
            if ($parts !== []) {
                $changed[] = self::name($pkg) . ': ' . implode(', ', $parts);
            }
        }

        $changes = [];
        if ($added !== [])   $changes['packages_added']   = ['from' => null, 'to' => $added];
        if ($removed !== []) $changes['packages_removed'] = ['from' => $removed, 'to' => null];
        if ($changed !== []) $changes['packages_changed'] = ['from' => null, 'to' => $changed];

        return $changes;
    }

    /** @return array<string, array> */
    private static function byId(mixed $packages): array
    {
        $result = [];
        foreach (is_array($packages) ? $packages : [] as $i => $p) {
            if (is_array($p)) {
                // Ohne ID (Altdaten) über die Position — besser als gar nicht vergleichen.
                $result[(string) ($p['id'] ?? 'idx-' . $i)] = $p;
            }
        }

        return $result;
    }

    private static function name(array $p): string
    {
        $name = trim((string) ($p['name'] ?? ''));

        return $name !== '' ? $name : 'Unbenanntes Package';
    }

    private static function fmt(string $field, mixed $v): string
    {
        if ($v === null || $v === '') {
            return $field === 'totalQuantity' ? 'unbegrenzt' : '—';
        }

        return match ($field) {
            'active'         => $v ? 'aktiv' : 'inaktiv',
            'pricePerPerson' => number_format((float) $v, 2, ',', '.') . ' €',
            default          => is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE),
        };
    }
}
