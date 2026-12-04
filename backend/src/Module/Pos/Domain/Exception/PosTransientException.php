<?php

declare(strict_types=1);

namespace App\Module\Pos\Domain\Exception;

/**
 * Vorübergehender Fehler (Netz, Timeout, HTTP 5xx, HTTP 429). Der Sync versucht
 * es später erneut — mit wachsendem Abstand (PosSyncState::recordFailure).
 */
final class PosTransientException extends PosException
{
    public function __construct(
        string $message,
        /** Vom Server verlangte Wartezeit (Retry-After), falls angegeben. */
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($message);
    }
}
