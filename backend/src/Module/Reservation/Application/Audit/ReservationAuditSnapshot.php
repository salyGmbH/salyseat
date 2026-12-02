<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Audit;

use App\Module\Reservation\Domain\Entity\Reservation;

/**
 * Ermittelt für den Audit-Trail, welche Felder eine Bearbeitung tatsächlich
 * geändert hat (z. B. "Tisch 4 → 7", "19:00 → 19:30").
 *
 * Der Vorher-Zustand muss als Werte-Array VOR dem Handler-Aufruf festgehalten
 * werden — der Handler arbeitet auf derselben Entity-Instanz (Identity Map),
 * ein späterer Blick auf das Objekt zeigt also schon den neuen Stand.
 *
 * Status ist bewusst nicht enthalten: Statuswechsel haben eigene Aktionen
 * (confirmed, seated, cancelled …).
 */
final class ReservationAuditSnapshot
{
    /** @return array<string, scalar|array|null> */
    public static function of(Reservation $r): array
    {
        $tableIds = $r->getTableIds();
        if ($tableIds === null || $tableIds === []) {
            $tableIds = $r->getTableNumber() !== null ? [$r->getTableNumber()] : [];
        }
        $tableIds = array_map('intval', array_values($tableIds));
        sort($tableIds);

        return [
            'guest_name'       => $r->getGuestName(),
            'guest_first_name' => $r->getGuestFirstName(),
            'guest_phone'      => $r->getGuestPhone(),
            'party_size'       => $r->getPartySize(),
            'kinder_stuehle'   => $r->getKinderStuehle(),
            'starts_at'        => $r->getStartsAt()->format('Y-m-d H:i'),
            'duration_minutes' => intdiv($r->getEndsAt()->getTimestamp() - $r->getStartsAt()->getTimestamp(), 60),
            'tables'           => $tableIds,
            'venue'            => $r->getVenue()->getName(),
            'occasion'         => $r->getOccasion(),
            'notes'            => $r->getGuestNotes(),
        ];
    }

    /**
     * @return array<string, array{from: mixed, to: mixed}> leer, wenn sich nichts geändert hat
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $field => $to) {
            $from = $before[$field] ?? null;
            // '' und null gleich behandeln — das Frontend schickt leere Felder
            // mal als '' und mal gar nicht, das ist keine echte Änderung.
            if (($from === '' ? null : $from) === ($to === '' ? null : $to)) {
                continue;
            }
            $changes[$field] = ['from' => $from, 'to' => $to];
        }

        return $changes;
    }
}
