<?php

declare(strict_types=1);

namespace App\Module\Auth\Infrastructure\Persistence;

use App\Module\Auth\Domain\Entity\PasswordResetToken;
use App\Module\Auth\Domain\Repository\PasswordResetTokenRepositoryInterface;
use App\Module\User\Domain\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

class DoctrinePasswordResetTokenRepository extends ServiceEntityRepository implements PasswordResetTokenRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PasswordResetToken::class);
    }

    public function save(PasswordResetToken $token): void
    {
        $this->getEntityManager()->persist($token);
        $this->getEntityManager()->flush();
    }

    public function findByHash(string $tokenHash): ?PasswordResetToken
    {
        return $this->findOneBy(['tokenHash' => $tokenHash]);
    }

    public function consume(PasswordResetToken $token, \DateTimeImmutable $now): bool
    {
        $deleted = $this->getEntityManager()->createQueryBuilder()
            ->delete(PasswordResetToken::class, 't')
            ->where('t.id = :id')
            ->andWhere('t.expiresAt > :now')
            ->setParameter('id', $token->getId(), 'uuid')
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->execute();

        return $deleted === 1;
    }

    public function deleteAllForUser(User $user): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->delete(PasswordResetToken::class, 't')
            ->where('t.user = :user')
            ->setParameter('user', $user->getId(), 'uuid')
            ->getQuery()
            ->execute();
    }
}
