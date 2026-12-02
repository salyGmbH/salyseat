<?php

declare(strict_types=1);

namespace App\Module\Auth\Application;

/**
 * Regeln für NEUE Passwörter (Reset, "Passwort ändern").
 *
 * Bewusst nur Länge + Ausschluss der E-Mail als Passwort, keine Zeichenklassen-
 * Pflicht (NIST 800-63B: Länge schlägt Komplexitätsregeln). Der Login prüft
 * weiterhin nur min. 4 Zeichen, damit bestehende Konten mit kürzeren Passwörtern
 * sich anmelden und dann auf ein gültiges umstellen können.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 10;
    public const MAX_LENGTH = 128;

    /** @throws \DomainException */
    public static function assertValid(string $plainPassword, string $email): void
    {
        $length = mb_strlen($plainPassword);

        if ($length < self::MIN_LENGTH) {
            throw new \DomainException(sprintf('Das Passwort muss mindestens %d Zeichen lang sein.', self::MIN_LENGTH));
        }
        if ($length > self::MAX_LENGTH) {
            throw new \DomainException(sprintf('Das Passwort darf höchstens %d Zeichen lang sein.', self::MAX_LENGTH));
        }
        if (mb_strtolower($plainPassword) === mb_strtolower($email)) {
            throw new \DomainException('Das Passwort darf nicht der E-Mail-Adresse entsprechen.');
        }
    }
}
