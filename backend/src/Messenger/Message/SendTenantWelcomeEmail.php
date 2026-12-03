<?php

declare(strict_types=1);

namespace App\Messenger\Message;

/**
 * Willkommens-Mail an den Admin eines neu angelegten Tenants.
 *
 * Bewusst KEIN Passwort in der Message: Das vergibt der Plattform-Betreiber
 * beim Anlegen und teilt es separat mit — so landet es weder in der Redis-Queue
 * noch in der Failed-Transport-Tabelle noch im Postfach.
 */
final readonly class SendTenantWelcomeEmail
{
    public function __construct(
        public string $tenantId,
        public string $email,
        public int    $adminStaffNumber,
    ) {}
}
