<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Shift\Application\Command\AutoCloseForgottenClockOuts\AutoCloseForgottenClockOutsHandler;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Beendet vergessene Stempelungen (Zeiterfassung) nach der Höchstdauer des
 * Tenants und markiert sie zur Prüfung — s. AutoCloseForgottenClockOutsHandler.
 *
 * Läuft alle 15 Minuten per Docker-Compose-Loop (Service time_clock_scheduler).
 */
#[AsCommand(
    name: 'app:time-clock:auto-close',
    description: 'Beendet vergessene Stempelungen nach der Höchstdauer und markiert sie zur Prüfung.',
)]
final class TimeClockAutoCloseCommand extends Command
{
    public function __construct(
        private readonly AutoCloseForgottenClockOutsHandler $handler,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $closed = ($this->handler)(new \DateTimeImmutable());
        $output->writeln(sprintf('%d vergessene Stempelung(en) automatisch beendet.', $closed));

        return Command::SUCCESS;
    }
}
