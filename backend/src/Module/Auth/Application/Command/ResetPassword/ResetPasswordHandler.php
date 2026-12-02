<?php

declare(strict_types=1);

namespace App\Module\Auth\Application\Command\ResetPassword;

use App\Module\Auth\Application\PasswordPolicy;
use App\Module\Auth\Domain\Entity\PasswordResetToken;
use App\Module\Auth\Domain\Repository\PasswordResetTokenRepositoryInterface;
use App\Module\User\Domain\Repository\UserRepositoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class ResetPasswordHandler
{
    private const INVALID_LINK = 'Dieser Link ist ungültig oder abgelaufen. Bitte fordere einen neuen an.';

    public function __construct(
        private readonly UserRepositoryInterface               $users,
        private readonly PasswordResetTokenRepositoryInterface $tokens,
        private readonly UserPasswordHasherInterface           $hasher,
        private readonly LoggerInterface                       $logger,
    ) {}

    /** @throws \DomainException bei ungültigem/abgelaufenem/bereits benutztem Link oder unzulässigem Passwort */
    public function __invoke(ResetPasswordCommand $command): void
    {
        $now   = new \DateTimeImmutable();
        $token = $this->tokens->findByHash(PasswordResetToken::hash($command->plainToken));

        // Unbekannt, abgelaufen und bereits benutzt sind für den Aufrufer nicht
        // unterscheidbar (gleiche Meldung) — kein Hinweis, ob ein Token je existierte.
        if ($token === null || $token->isExpired($now)) {
            $this->logger->warning('Passwort-Reset mit ungültigem oder abgelaufenem Token abgelehnt.');
            throw new \DomainException(self::INVALID_LINK);
        }

        $user = $token->getUser();

        // Passwort ZUERST prüfen, bevor das Token verbraucht wird: ein zu kurzes
        // Passwort darf den Link nicht verbrennen, sonst muss der Nutzer wegen
        // eines Tippfehlers eine neue Mail anfordern.
        PasswordPolicy::assertValid($command->newPassword, $user->getEmail());

        // Atomar einlösen — bei zwei parallelen Requests mit demselben Link gewinnt genau einer.
        if (!$this->tokens->consume($token, $now)) {
            $this->logger->warning('Passwort-Reset: Token war bereits eingelöst oder abgelaufen.', [
                'user_id' => $user->getId()->toRfc4122(),
            ]);
            throw new \DomainException(self::INVALID_LINK);
        }

        // changePassword() setzt passwordChangedAt → alle bisherigen JWTs (auch die
        // eines Angreifers, der das alte Passwort kannte) werden ab sofort abgelehnt.
        $user->changePassword($this->hasher->hashPassword($user, $command->newPassword), $now);
        $this->users->save($user);

        // Weitere offene Links dieses Kontos sind damit ebenfalls wertlos.
        $this->tokens->deleteAllForUser($user);

        $this->logger->info('Passwort per Reset-Link geändert', ['user_id' => $user->getId()->toRfc4122()]);
    }
}
