<?php

declare(strict_types=1);

namespace App\Module\Auth\Domain\Repository;

use App\Module\Auth\Domain\Entity\PasswordResetToken;
use App\Module\User\Domain\Entity\User;

interface PasswordResetTokenRepositoryInterface
{
    public function save(PasswordResetToken $token): void;

    public function findByHash(string $tokenHash): ?PasswordResetToken;

    /**
     * Löst das Token atomar ein (DELETE ... WHERE id = ? AND expires_at > ?).
     *
     * Zwei parallele Requests mit demselben Link: genau einer bekommt true,
     * der andere false. Ein "prüfen, dann später löschen" hätte dazwischen
     * ein Fenster, in dem beide erfolgreich wären.
     */
    public function consume(PasswordResetToken $token, \DateTimeImmutable $now): bool;

    public function deleteAllForUser(User $user): void;
}
