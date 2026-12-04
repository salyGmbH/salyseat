<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application\Query;

use App\Module\Pos\Infrastructure\Persistence\DoctrinePosReceiptRepository;
use App\Module\Pos\Infrastructure\Persistence\DoctrinePosSyncStateRepository;
use App\Module\Tenant\Application\TenantEntitlements;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final class DashboardStatsHandler
{
    public function __construct(
        private readonly Connection $dbal,
        private readonly EntityManagerInterface $em,
        private readonly TenantEntitlements $entitlements,
        private readonly DoctrinePosReceiptRepository $posReceipts,
        private readonly DoctrinePosSyncStateRepository $posSyncStates,
    ) {}

    public function __invoke(DashboardStatsQuery $query): array
    {
        $tenantId      = $query->tenantId;
        $todayStart    = new \DateTimeImmutable('today midnight');
        $tomorrowStart = new \DateTimeImmutable('tomorrow midnight');
        $dayAfterStart = new \DateTimeImmutable('+2 days midnight');
        $weekStart     = new \DateTimeImmutable('monday this week midnight');
        $weekEnd       = (new \DateTimeImmutable('sunday this week midnight'))->modify('+1 day');

        return [
            'today'    => $this->periodStats($tenantId, $todayStart, $tomorrowStart),
            'tomorrow' => $this->periodStats($tenantId, $tomorrowStart, $dayAfterStart),
            'week'     => $this->periodStats($tenantId, $weekStart, $weekEnd),
            'venues'   => $this->countVenues($tenantId),
            // null = Add-on "Speisekarte" nicht gebucht → Dashboard blendet die Kachel aus.
            'preorders_today' => $this->preordersToday($tenantId, $todayStart, $tomorrowStart),
            // null = keine Kassenschnittstelle → Kachel zeigt "—".
            'revenue_today'   => $this->revenueToday($tenantId, $todayStart, $tomorrowStart),
        ];
    }

    /**
     * Umsatz heute aus der Kassenschnittstelle (bezahlte Verkaufsbelege, brutto).
     * null statt 0, solange noch nie erfolgreich abgerufen wurde — sonst stünde
     * "0 €" da, obwohl wir es schlicht nicht wissen.
     */
    private function revenueToday(string $tenantId, \DateTimeImmutable $from, \DateTimeImmutable $to): ?float
    {
        $tenant = $this->em->find(Tenant::class, $tenantId);
        if ($tenant === null || !$this->entitlements->hasAddon($tenant, 'pos')) {
            return null;
        }
        if ($this->posSyncStates->findForTenant($tenant)?->getLastSuccessAt() === null) {
            return null;
        }

        // Nur für die Anzeige (gerundet auf ganze Euro) — daher float unkritisch.
        return (float) $this->posReceipts->paidGrossBetween($tenantId, $from, $to);
    }

    /**
     * Essenswünsche für heute: wie viele Reservierungen kommen mit Wünschen,
     * wie viele Gerichte insgesamt, und die häufigsten Gerichte (Top 5).
     * Stornierte/No-Show-Reservierungen zählen nicht — wie in der Küchen-Übersicht.
     * Tenant-Filter über venues (reservation_preorder_items hat keine tenant_id).
     */
    private function preordersToday(string $tenantId, \DateTimeImmutable $from, \DateTimeImmutable $to): ?array
    {
        $tenant = $this->em->find(Tenant::class, $tenantId);
        if ($tenant === null || !$this->entitlements->hasAddon($tenant, 'speisekarte')) {
            return null;
        }

        $rows = $this->dbal->fetchAllAssociative(
            "SELECT p.dish_id, p.dish_name, SUM(p.quantity) AS qty
               FROM reservation_preorder_items p
               JOIN reservations r ON r.id = p.reservation_id
               JOIN venues       v ON v.id = r.venue_id
              WHERE v.tenant_id = UNHEX(REPLACE(?, '-', ''))
                AND r.starts_at >= ?
                AND r.starts_at <  ?
                AND r.status NOT IN ('cancelled', 'no_show')
              GROUP BY p.dish_id, p.dish_name
              ORDER BY qty DESC, p.dish_name ASC",
            [$tenantId, $from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')],
        );

        // Reservierungen separat zählen — über die Gerichte summiert würde eine
        // Reservierung mit 3 Gerichten dreimal zählen.
        $reservations = (int) $this->dbal->fetchOne(
            "SELECT COUNT(DISTINCT p.reservation_id)
               FROM reservation_preorder_items p
               JOIN reservations r ON r.id = p.reservation_id
               JOIN venues       v ON v.id = r.venue_id
              WHERE v.tenant_id = UNHEX(REPLACE(?, '-', ''))
                AND r.starts_at >= ?
                AND r.starts_at <  ?
                AND r.status NOT IN ('cancelled', 'no_show')",
            [$tenantId, $from->format('Y-m-d H:i:s'), $to->format('Y-m-d H:i:s')],
        );

        return [
            'reservations' => $reservations,
            'dishes'       => array_sum(array_map(static fn (array $r) => (int) $r['qty'], $rows)),
            'top'          => array_map(static fn (array $r) => [
                'name'     => (string) $r['dish_name'],
                'quantity' => (int) $r['qty'],
            ], array_slice($rows, 0, 5)),
        ];
    }

    private function periodStats(string $tenantId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->dbal->fetchAllAssociative(
            'SELECT r.status,
                    COUNT(r.id)                     AS cnt,
                    COALESCE(SUM(r.party_size), 0)  AS guests
               FROM reservations r
               JOIN venues v ON v.id = r.venue_id
              WHERE v.tenant_id = UNHEX(REPLACE(?, \'-\', \'\'))
                AND r.starts_at >= ?
                AND r.starts_at <  ?
              GROUP BY r.status',
            [
                $tenantId,
                $from->format('Y-m-d H:i:s'),
                $to->format('Y-m-d H:i:s'),
            ],
        );

        $byStatus = [];
        foreach ($rows as $row) {
            $byStatus[$row['status']] = [
                'count'  => (int) $row['cnt'],
                'guests' => (int) $row['guests'],
            ];
        }

        // Gesamtzahl = alle sinnvollen Buchungen (ohne Stornierungen / No-Shows)
        $countStatuses = ['pending', 'confirmed', 'seated', 'cleanup', 'completed'];
        $total  = 0;
        $guests = 0;
        foreach ($countStatuses as $s) {
            $total  += $byStatus[$s]['count']  ?? 0;
            $guests += $byStatus[$s]['guests'] ?? 0;
        }

        $seatedCount  = ($byStatus['seated']['count']  ?? 0) + ($byStatus['cleanup']['count']  ?? 0);
        $seatedGuests = ($byStatus['seated']['guests'] ?? 0) + ($byStatus['cleanup']['guests'] ?? 0);

        return [
            'total'         => $total,
            'guests'        => $guests,
            'pending'       => $byStatus['pending']['count']   ?? 0,
            'confirmed'     => $byStatus['confirmed']['count'] ?? 0,
            'seated'        => $seatedCount,
            'seated_guests' => $seatedGuests,
            'completed'     => $byStatus['completed']['count'] ?? 0,
            'cancelled'     => $byStatus['cancelled']['count'] ?? 0,
            'no_show'       => $byStatus['no_show']['count']   ?? 0,
        ];
    }

    private function countVenues(string $tenantId): int
    {
        return (int) $this->dbal->fetchOne(
            'SELECT COUNT(v.id)
               FROM venues v
              WHERE v.tenant_id = UNHEX(REPLACE(?, \'-\', \'\'))
                AND v.active = 1',
            [$tenantId],
        );
    }
}
