<?php

declare(strict_types=1);

namespace App\Messenger\Message;

/**
 * Bewusst nur die E-Mail-Adresse: Token-Erzeugung und Versand passieren im
 * Worker. Das Klartext-Token landet so weder in der Redis-Queue noch in der
 * Failed-Transport-Tabelle (`doctrine://default?queue_name=failed`).
 */
final readonly class SendPasswordResetEmail
{
    public function __construct(
        public string $email,
    ) {}
}
