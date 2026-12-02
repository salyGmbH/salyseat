<?php

declare(strict_types=1);

namespace App\Module\Auth\Application\Command\ResetPassword;

final readonly class ResetPasswordCommand
{
    public function __construct(
        public string $plainToken,
        public string $newPassword,
    ) {}
}
