<?php

declare(strict_types=1);

namespace App\Module\Auth\Application\Command\ChangePassword;

use App\Module\User\Domain\Entity\User;

final readonly class ChangePasswordCommand
{
    public function __construct(
        public User   $user,
        public string $currentPassword,
        public string $newPassword,
    ) {}
}
