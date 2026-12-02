<?php

declare(strict_types=1);

namespace App\Module\Availability\Application\Audit;

use App\Module\Availability\Domain\Entity\OpeningHours;
use App\Module\Availability\Domain\Entity\SpecialClosing;

/**
 * Lesbare Darstellung von Öffnungszeiten/Sondertagen für den Audit-Trail,
 * z. B. "Montag: 12:00–22:00 (Pause 15:00–17:00) → geschlossen".
 */
final class OpeningHoursAuditFormatter
{
    private const DAY_KEYS = ['weekday_0', 'weekday_1', 'weekday_2', 'weekday_3', 'weekday_4', 'weekday_5', 'weekday_6'];

    /**
     * @param OpeningHours[] $hours
     * @return array<string, string> weekday_N → Darstellung (fehlende Tage = geschlossen)
     */
    public static function snapshot(array $hours): array
    {
        $result = array_fill_keys(self::DAY_KEYS, 'geschlossen');
        foreach ($hours as $oh) {
            $result['weekday_' . $oh->getWeekday()] = self::day($oh);
        }

        return $result;
    }

    /** @return array<string, array{from: string, to: string}> */
    public static function diff(array $before, array $after): array
    {
        $changes = [];
        foreach (self::DAY_KEYS as $key) {
            if (($before[$key] ?? null) !== ($after[$key] ?? null)) {
                $changes[$key] = ['from' => $before[$key] ?? 'geschlossen', 'to' => $after[$key] ?? 'geschlossen'];
            }
        }

        return $changes;
    }

    /** @return array<string, array{from: mixed, to: mixed}> */
    public static function closing(SpecialClosing $sc, bool $deleted): array
    {
        $from = $sc->getDateFrom()->format('d.m.Y');
        $to   = $sc->getDateTo()->format('d.m.Y');
        $info = [
            'period' => $from === $to ? $from : $from . ' – ' . $to,
            'hours'  => $sc->isFullDay()
                ? 'ganztägig geschlossen'
                : sprintf('geöffnet %s–%s', self::time($sc->getOpenTime()), self::time($sc->getCloseTime())),
            'reason' => $sc->getReason(),
        ];

        $changes = [];
        foreach ($info as $field => $value) {
            if ($value !== null && $value !== '') {
                $changes[$field] = $deleted ? ['from' => $value, 'to' => null] : ['from' => null, 'to' => $value];
            }
        }

        return $changes;
    }

    private static function day(OpeningHours $oh): string
    {
        if (!$oh->isOpen()) {
            return 'geschlossen';
        }
        $text = sprintf('%s–%s', self::time($oh->getOpenTime()), self::time($oh->getCloseTime()));

        $breaks = [];
        foreach ($oh->getBreaks() ?? [] as $b) {
            if (is_array($b) && ($b['from'] ?? '') !== '' && ($b['to'] ?? '') !== '') {
                $breaks[] = self::time($b['from']) . '–' . self::time($b['to']);
            }
        }

        return $breaks !== [] ? $text . ' (Pause ' . implode(', ', $breaks) . ')' : $text;
    }

    /** "12:00:00" → "12:00" */
    private static function time(?string $t): string
    {
        return $t !== null && $t !== '' ? substr($t, 0, 5) : '?';
    }
}
