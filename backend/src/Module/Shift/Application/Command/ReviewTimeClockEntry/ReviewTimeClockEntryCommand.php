<?php

declare(strict_types=1);

namespace App\Module\Shift\Application\Command\ReviewTimeClockEntry;

final readonly class ReviewTimeClockEntryCommand
{
    public const CONFIRM = 'confirm';
    public const CORRECT = 'correct';
    /** Fehlstempelung entfernen (weich, mit Grund) */
    public const DELETE  = 'delete';

    public function __construct(
        public string $tenantId,
        public string $entryId,
        /** confirm | correct | delete */
        public string $action,
        /** Name der prüfenden Person (Verlauf) */
        public string $by,
        public ?\DateTimeImmutable $clockIn = null,
        public ?\DateTimeImmutable $clockOut = null,
        public ?string $reason = null,
    ) {}
}
