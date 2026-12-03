<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Module\Tenant\Application\Menu\PreorderMenuSource;
use App\Module\User\Domain\Entity\User;
use App\Module\Venue\Domain\Entity\Venue;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * Küchen-Übersicht der Essenswünsche (unverbindliche Vorauswahl aus dem Widget).
 */
#[Route('/preorders')]
class PreorderController extends AbstractController
{
    /** Diese Reservierungen kommen nicht (mehr) — ihre Wünsche zählen nicht für die Planung. */
    private const EXCLUDED_STATUSES = ['cancelled', 'no_show'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Connection $dbal,
    ) {}

    /**
     * GET /api/v1/admin/preorders?venue_id=<uuid>&date=YYYY-MM-DD
     *
     * Liefert für einen Raum und Tag:
     *  - totals:       Summe pro Gericht (für die Küche), nach Rubrik gruppierbar
     *  - reservations: Wünsche je Reservierung (Uhrzeit, Gast, Tisch)
     */
    #[Route('', name: 'admin_preorders_day', methods: ['GET'])]
    public function day(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant zugewiesen.'], Response::HTTP_FORBIDDEN);
        }

        // Tenant-Isolation: Venue muss zum Tenant des Admins gehören.
        $venueId = (string) $request->query->get('venue_id', '');
        $venue   = Uuid::isValid($venueId) ? $this->em->getRepository(Venue::class)->find($venueId) : null;
        if ($venue === null || $venue->getTenant() !== $tenant) {
            return $this->json(['error' => 'Venue nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $request->query->get('date', ''));
        if ($day === false) {
            return $this->json(['error' => 'date (YYYY-MM-DD) ist erforderlich.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Eine Abfrage für alles; Summen werden unten in PHP gebildet. Treiber ist
        // idx_reservations_venue_starts, die Wünsche kommen über den FK-Index.
        $rows = $this->dbal->fetchAllAssociative(
            'SELECT r.id AS reservation_id, r.starts_at, r.guest_name, r.guest_first_name,
                    r.party_size, r.table_number, r.table_ids, r.status,
                    p.dish_id, p.dish_name, p.section_title, p.quantity
               FROM reservations r
               JOIN reservation_preorder_items p ON p.reservation_id = r.id
              WHERE r.venue_id = :venue
                AND r.starts_at >= :from
                AND r.starts_at <  :to
                AND r.status NOT IN (:excluded1, :excluded2)
              ORDER BY r.starts_at ASC, p.section_title ASC, p.dish_name ASC',
            [
                'venue'     => $venue->getId()->toBinary(),
                'from'      => $day->format('Y-m-d 00:00:00'),
                'to'        => $day->modify('+1 day')->format('Y-m-d 00:00:00'),
                'excluded1' => self::EXCLUDED_STATUSES[0],
                'excluded2' => self::EXCLUDED_STATUSES[1],
            ],
            ['venue' => ParameterType::BINARY],
        );

        $totals       = [];
        $reservations = [];
        foreach ($rows as $row) {
            $resId = Uuid::fromBinary($row['reservation_id'])->toRfc4122();

            // Summe pro Gericht — Schlüssel dish_id; Name/Rubrik aus dem jüngsten
            // Snapshot (bei umbenannten Gerichten gewinnt der zuletzt gebuchte Name).
            $key = (string) $row['dish_id'];
            $totals[$key] ??= [
                'dish_id'       => $key,
                'dish_name'     => $row['dish_name'],
                'section_title' => $row['section_title'],
                'quantity'      => 0,
                'reservations'  => 0,
            ];
            $totals[$key]['quantity']     += (int) $row['quantity'];
            $totals[$key]['reservations'] += 1;

            if (!isset($reservations[$resId])) {
                $tableIds = $row['table_ids'] !== null ? json_decode((string) $row['table_ids'], true) : null;
                if (!is_array($tableIds) || $tableIds === []) {
                    $tableIds = $row['table_number'] !== null ? [(int) $row['table_number']] : [];
                }
                $reservations[$resId] = [
                    'reservation_id'   => $resId,
                    'starts_at'        => (new \DateTimeImmutable($row['starts_at']))->format(\DateTimeInterface::ATOM),
                    'guest_name'       => $row['guest_name'],
                    'guest_first_name' => $row['guest_first_name'],
                    'party_size'       => (int) $row['party_size'],
                    'table_ids'        => array_map('intval', $tableIds),
                    'status'           => $row['status'],
                    'items'            => [],
                ];
            }
            $reservations[$resId]['items'][] = [
                'dish_id'       => $key,
                'dish_name'     => $row['dish_name'],
                'section_title' => $row['section_title'],
                'quantity'      => (int) $row['quantity'],
            ];
        }

        // Küche: in der Reihenfolge der aktuellen Speisekarte (Vorspeisen → Hauptgänge
        // → Desserts …). Gerichte, die inzwischen nicht mehr auf der Karte stehen,
        // kommen ans Ende, dort nach Menge.
        $order = [];
        $pos   = 0;
        foreach (PreorderMenuSource::sections($tenant->getUiSettings() ?? []) as $section) {
            foreach (is_array($section) ? ($section['gerichte'] ?? []) : [] as $g) {
                if (is_array($g) && ($g['id'] ?? '') !== '') {
                    $order[(string) $g['id']] = $pos++;
                }
            }
        }
        $totals = array_values($totals);
        usort($totals, static fn (array $a, array $b) =>
            [$order[$a['dish_id']] ?? PHP_INT_MAX, -$a['quantity'], $a['dish_name']]
            <=> [$order[$b['dish_id']] ?? PHP_INT_MAX, -$b['quantity'], $b['dish_name']]);

        return $this->json([
            'date'         => $day->format('Y-m-d'),
            'totals'       => $totals,
            'reservations' => array_values($reservations),
        ]);
    }
}
