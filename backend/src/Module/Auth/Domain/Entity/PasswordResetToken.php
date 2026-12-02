<?php

declare(strict_types=1);

namespace App\Module\Auth\Domain\Entity;

use App\Module\User\Domain\Entity\User;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Einmal-Token für "Passwort vergessen".
 *
 * In der DB liegt ausschließlich der SHA-256-Hash. Das Klartext-Token existiert
 * nur in der Mail an den Nutzer — ein DB-Leak (Backup, SQL-Injection, Adminer)
 * ergibt damit keine einlösbaren Links. SHA-256 statt bcrypt/argon2 ist hier
 * bewusst: das Token hat 256 Bit Entropie, ein Brute-Force gegen den Hash ist
 * aussichtslos, und der Hash muss für die Suche per Index deterministisch sein.
 *
 * Es gibt kein "used"-Flag: ein eingelöstes (oder ersetztes) Token wird
 * gelöscht. Die Tabelle enthält damit pro Nutzer höchstens einen Eintrag.
 */
#[ORM\Entity]
#[ORM\Table(name: 'password_reset_tokens')]
#[ORM\Index(name: 'idx_password_reset_user', columns: ['user_id'])]
class PasswordResetToken
{
    /** Gültigkeit des Links. */
    public const TTL_SECONDS = 3600;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\Column(length: 64, unique: true)]
    private string $tokenHash;

    #[ORM\Column]
    private \DateTimeImmutable $expiresAt;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    private function __construct(User $user, string $tokenHash, \DateTimeImmutable $now)
    {
        $this->id        = Uuid::v7();
        $this->user      = $user;
        $this->tokenHash = $tokenHash;
        $this->createdAt = $now;
        $this->expiresAt = $now->modify('+' . self::TTL_SECONDS . ' seconds');
    }

    /**
     * @return array{0: self, 1: string} [Entity, Klartext-Token] — das Klartext-Token
     *                                   wird nirgends gespeichert.
     */
    public static function issue(User $user, \DateTimeImmutable $now): array
    {
        $plain = bin2hex(random_bytes(32));

        return [new self($user, self::hash($plain), $now), $plain];
    }

    public static function hash(string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return $this->expiresAt <= $now;
    }
}
