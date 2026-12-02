<?php

declare(strict_types=1);

namespace App\Module\Auth\Application\Command\RequestPasswordReset;

use App\Module\Auth\Domain\Entity\PasswordResetToken;
use App\Module\Auth\Domain\Repository\PasswordResetTokenRepositoryInterface;
use App\Module\User\Domain\Repository\UserRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Wird ausschließlich aus dem Messenger-Worker aufgerufen (siehe
 * SendPasswordResetEmailHandler), NICHT im HTTP-Request. Grund: Der Request
 * antwortet für bekannte und unbekannte E-Mail-Adressen exakt gleich schnell,
 * weil er nur eine Message ablegt. Mit DB-Lookup + Token-Insert im Request wäre
 * der Unterschied per Zeitmessung erkennbar (User-Enumeration).
 */
final class RequestPasswordResetHandler
{
    public function __construct(
        private readonly UserRepositoryInterface               $users,
        private readonly PasswordResetTokenRepositoryInterface $tokens,
        private readonly LoggerInterface                       $logger,
    ) {}

    /** @return PasswordResetRequest|null null = kein (Tenant-)Konto zu dieser E-Mail (es wird nichts versendet) */
    public function __invoke(RequestPasswordResetCommand $command): ?PasswordResetRequest
    {
        $user = $this->users->findByEmail(trim($command->email));

        if ($user === null) {
            $this->logger->info('Passwort-Reset angefordert für unbekannte E-Mail-Adresse — keine Mail versendet.');

            return null;
        }

        // Plattform-Betreiber (kein Tenant) bekommen bewusst KEINEN Reset-Link:
        // Die Superadmin-App hat keine "Passwort vergessen"-Seite, und ein per
        // Mail zurücksetzbares Konto mit tenantübergreifenden Rechten wäre ein
        // unnötig großes Angriffsziel (Übernahme des Postfachs = Übernahme der
        // Plattform). Die Antwort an den Aufrufer bleibt identisch (202).
        if ($user->getTenant() === null) {
            $this->logger->info('Passwort-Reset für Plattform-Konto angefordert — nicht unterstützt, keine Mail versendet.', [
                'user_id' => $user->getId()->toRfc4122(),
            ]);

            return null;
        }

        // Ein neuer Link ersetzt alle früheren: es gibt nie mehr als einen
        // gültigen Link pro Konto, und die Tabelle wächst nicht.
        $this->tokens->deleteAllForUser($user);

        [$token, $plainToken] = PasswordResetToken::issue($user, new \DateTimeImmutable());
        $this->tokens->save($token);

        $this->logger->info('Passwort-Reset-Link erzeugt', ['user_id' => $user->getId()->toRfc4122()]);

        return new PasswordResetRequest(
            email:          $user->getEmail(),
            displayName:    $user->getDisplayName(),
            plainToken:     $plainToken,
            expiresAt:      $token->getExpiresAt(),
        );
    }
}
