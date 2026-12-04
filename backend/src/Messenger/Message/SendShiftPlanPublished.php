<?php

declare(strict_types=1);

namespace App\Messenger\Message;

/**
 * Mail an einen Mitarbeiter, sobald eine Schichtplan-Woche veröffentlicht
 * (oder nach Veröffentlichung geändert) wurde — mit seinen Schichten als Text.
 */
final readonly class SendShiftPlanPublished
{
    /**
     * @param list<string> $lines Eine Zeile je Schicht, z. B. "Mo 16.11. · Früh 07:00–15:00"
     */
    public function __construct(
        public string $tenantId,
        public string $recipientEmail,
        public string $recipientName,
        public string $venueName,
        public string $weekLabel,
        public array  $lines,
        public bool   $isUpdate,
    ) {}
}
