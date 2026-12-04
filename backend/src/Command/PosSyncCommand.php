<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Pos\Application\SyncPosReceipts\SyncPosReceiptsHandler;
use App\Module\Tenant\Application\TenantEntitlements;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Kassenschnittstelle: Belege aller fälligen Tenants aus der Kasse lesen
 * (nur lesend) — s. SyncPosReceiptsHandler.
 *
 * Läuft jede Minute per Docker-Compose-Loop (Service pos_sync_scheduler). Ob ein
 * Tenant wirklich abgefragt wird, entscheidet PosSyncState (Intervall, Backoff,
 * Pause) — der Loop-Takt allein erzeugt also keine zusätzlichen Anfragen.
 *
 * Bewusst synchron statt über Messenger: dessen Retry-Strategie würde
 * fehlgeschlagene Abrufe sofort wiederholen und den Backoff aushebeln.
 */
#[AsCommand(
    name: 'app:pos:sync',
    description: 'Liest neue Belege aus angebundenen Kassensystemen (nur lesend).',
)]
final class PosSyncCommand extends Command
{
    /** Ein Lauf darf den nächsten Loop-Takt nicht überholen. */
    private const TIME_BUDGET_SECONDS = 50;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TenantEntitlements $entitlements,
        private readonly SyncPosReceiptsHandler $sync,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $started = microtime(true);

        /** @var list<Tenant> $tenants */
        $tenants = $this->em->createQueryBuilder()
            ->select('t')->from(Tenant::class, 't')
            ->where('t.posConfig IS NOT NULL')
            ->getQuery()->getResult();

        $done = 0;
        foreach ($tenants as $tenant) {
            if (microtime(true) - $started > self::TIME_BUDGET_SECONDS) {
                $output->writeln('Zeitbudget erreicht — restliche Tenants im nächsten Lauf.');
                break;
            }
            // Add-on gekündigt → nicht mehr abfragen (Zugangsdaten bleiben gespeichert).
            if (!$tenant->isActive() || !$this->entitlements->hasAddon($tenant, 'pos')) {
                continue;
            }

            $r = ($this->sync)($tenant, new \DateTimeImmutable());
            if ($r->outcome !== 'skipped') {
                $done++;
                $output->writeln(sprintf(
                    '%s: %s%s',
                    $tenant->getSlug(),
                    $r->outcome,
                    $r->outcome === 'synced' ? " ({$r->written} Belege, {$r->pages} Abruf/e)" : " — {$r->message}",
                ));
            }
        }

        $output->writeln(sprintf('%d Tenant(s) mit Kassen-Abruf.', $done));
        $this->em->clear(); // nächster Loop-Durchlauf startet frisch (neuer Prozess sowieso)

        return Command::SUCCESS;
    }
}
