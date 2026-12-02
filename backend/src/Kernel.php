<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * Reservierungszeiten liegen als "naive" Ortszeit in der DB (kein UTC).
     * Jede Berechnung gegen "jetzt" (Erinnerungen, Bewertungs-/Win-back-Mails,
     * Auto-Checkout …) muss deshalb in derselben Zeitzone laufen. Bisher kam
     * die nur aus der php.ini des php-fpm-Containers; Messenger-Worker und
     * Scheduler liefen in UTC, wodurch z. B. die 2-Stunden-Erinnerung erst zur
     * Startzeit der Reservierung rausging. Die Zeitzone wird jetzt beim Boot
     * fest gesetzt — unabhängig von php.ini und Container.
     */
    public function boot(): void
    {
        date_default_timezone_set(
            $_SERVER['APP_TIMEZONE'] ?? $_ENV['APP_TIMEZONE'] ?? 'Europe/Berlin',
        );

        parent::boot();
    }
}
