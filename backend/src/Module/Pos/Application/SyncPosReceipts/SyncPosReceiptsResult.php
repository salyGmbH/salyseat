<?php

declare(strict_types=1);

namespace App\Module\Pos\Application\SyncPosReceipts;

final class SyncPosReceiptsResult
{
    private function __construct(
        public readonly string $outcome, // synced | skipped | failed
        public readonly int $pages = 0,
        public readonly int $written = 0,
        public readonly int $skipped = 0,
        public readonly bool $morePending = false,
        public readonly ?string $message = null,
        public readonly bool $paused = false,
    ) {}

    public static function synced(int $pages, int $written, int $skipped, bool $more): self
    {
        return new self('synced', $pages, $written, $skipped, $more);
    }

    public static function skipped(string $reason): self
    {
        return new self('skipped', message: $reason);
    }

    public static function failed(string $message, bool $paused = false): self
    {
        return new self('failed', message: $message, paused: $paused);
    }
}
