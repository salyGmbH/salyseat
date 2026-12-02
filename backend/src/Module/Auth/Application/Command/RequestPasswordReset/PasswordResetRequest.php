<?php

declare(strict_types=1);

namespace App\Module\Auth\Application\Command\RequestPasswordReset;

/** Ergebnis für den Mailversand — enthält das einzige Exemplar des Klartext-Tokens. */
final readonly class PasswordResetRequest
{
    public function __construct(
        public string             $email,
        public ?string            $displayName,
        public string             $plainToken,
        public \DateTimeImmutable $expiresAt,
    ) {}
}
