<?php

declare(strict_types=1);

namespace App\Module\Audit\Application;

use Symfony\Component\Uid\Uuid;

/**
 * Wer eine Aktion ausgelöst hat: der eingeloggte User (immer, sofern vorhanden)
 * plus optional der per Mitarbeiter-ID-Abfrage angegebene Mitarbeiter.
 */
final class AuditActor
{
    public function __construct(
        public readonly ?Uuid   $userId,
        public readonly ?string $userLabel,
        public readonly ?int    $employeeNumber = null,
        public readonly ?string $staffName = null,
    ) {}
}
