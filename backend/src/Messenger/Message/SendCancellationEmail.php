<?php

declare(strict_types=1);

namespace App\Messenger\Message;

final readonly class SendCancellationEmail
{
    public function __construct(
        public string $reservationId,
        public string $guestEmail,
        public string $guestName,
        public string $startsAt,
        public string $venueName,
        public string $tenantId = '',
        public ?string $guestFirstName = null,
        public ?string $occasion = null,
    ) {}
}
