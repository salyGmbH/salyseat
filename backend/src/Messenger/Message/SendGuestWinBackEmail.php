<?php

declare(strict_types=1);

namespace App\Messenger\Message;

final readonly class SendGuestWinBackEmail
{
    public function __construct(
        public string $guestId,
        public string $guestEmail,
        public string $guestName,
        public string $tenantId,
        public string $bookingUrl,
        public string $unsubscribeUrl,
    ) {}
}
