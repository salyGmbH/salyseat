<?php

declare(strict_types=1);

namespace App\Messenger\Message;

final readonly class SendVoucherEmail
{
    /**
     * @param string $toEmail Ziel-Adresse dieser konkreten Mail — kann je nach
     *   emailTo-Auswahl der Empfänger, der Käufer oder der erstellende
     *   Admin-User sein (siehe $headingOverride/$introLine).
     * @param string|null $headingOverride Überschreibt die Standard-Überschrift
     *   „Ihr Gutschein" — genutzt für Käufer-/Admin-Kopien, die inhaltlich
     *   anders formuliert sind als die Geschenk-Mail an den Empfänger.
     * @param string|null $introLine Überschreibt den Standard-Einleitungssatz
     *   „$buyerName hat Ihnen einen Gutschein geschenkt."
     */
    public function __construct(
        public string $voucherId,
        public string $code,
        public float  $amount,
        public string $recipientName,
        public string $toEmail,
        public string $buyerName,
        public string $expiresAt,
        public string $venueName,
        public string $tenantId,
        public ?string $message = null,
        public ?string $headingOverride = null,
        public ?string $introLine = null,
    ) {}
}
