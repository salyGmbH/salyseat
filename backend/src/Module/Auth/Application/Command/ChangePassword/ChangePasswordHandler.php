<?php

declare(strict_types=1);

namespace App\Module\Auth\Application\Command\ChangePassword;

use App\Module\Auth\Application\Command\Login\LoginHandler;
use App\Module\Auth\Application\PasswordPolicy;
use App\Module\Auth\Domain\Repository\PasswordResetTokenRepositoryInterface;
use App\Module\User\Domain\Repository\UserRepositoryInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class ChangePasswordHandler
{
    public function __construct(
        private readonly UserRepositoryInterface               $users,
        private readonly PasswordResetTokenRepositoryInterface $tokens,
        private readonly UserPasswordHasherInterface           $hasher,
        private readonly JWTTokenManagerInterface              $jwtManager,
        private readonly LoggerInterface                       $logger,
    ) {}

    /**
     * @return string neues JWT für die laufende Sitzung. Alle bisherigen Tokens
     *                (auch das mit dem dieser Request kam) sind nach der Änderung
     *                ungültig; ohne neues Token würde die Änderung den Nutzer
     *                sofort selbst ausloggen.
     *
     * @throws \DomainException
     */
    public function __invoke(ChangePasswordCommand $command): string
    {
        $user = $command->user;

        if (!$this->hasher->isPasswordValid($user, $command->currentPassword)) {
            $this->logger->warning('Passwortänderung: aktuelles Passwort falsch.', [
                'user_id' => $user->getId()->toRfc4122(),
            ]);
            throw new \DomainException('Das aktuelle Passwort ist nicht korrekt.');
        }

        PasswordPolicy::assertValid($command->newPassword, $user->getEmail());

        if ($command->newPassword === $command->currentPassword) {
            throw new \DomainException('Das neue Passwort muss sich vom aktuellen unterscheiden.');
        }

        $now = new \DateTimeImmutable();
        $user->changePassword($this->hasher->hashPassword($user, $command->newPassword), $now);
        $this->users->save($user);

        // Ein zuvor angeforderter Reset-Link darf nach der Änderung nicht mehr funktionieren.
        $this->tokens->deleteAllForUser($user);

        $this->logger->info('Passwort vom Nutzer geändert', ['user_id' => $user->getId()->toRfc4122()]);

        // iat dieses Tokens == passwordChangedAt (sekundengenau) → wird akzeptiert;
        // der Listener lehnt nur iat < passwordChangedAt ab.
        return $this->jwtManager->createFromPayload($user, [
            'exp' => time() + LoginHandler::JWT_TTL,
        ]);
    }
}
