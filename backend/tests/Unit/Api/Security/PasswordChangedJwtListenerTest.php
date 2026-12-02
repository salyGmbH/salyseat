<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Security;

use App\Api\Security\PasswordChangedJwtListener;
use App\Module\User\Domain\Entity\User;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTAuthenticatedEvent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class PasswordChangedJwtListenerTest extends TestCase
{
    private function event(User $user, array $payload): JWTAuthenticatedEvent
    {
        return new JWTAuthenticatedEvent($payload, new UsernamePasswordToken($user, 'admin_api', $user->getRoles()));
    }

    private function user(?\DateTimeImmutable $changedAt): User
    {
        $user = new User('a@example.com');
        $user->setPassword('x');
        if ($changedAt !== null) {
            $user->changePassword('y', $changedAt);
        }

        return $user;
    }

    public function testUserWhoNeverChangedPasswordKeepsAllTokens(): void
    {
        (new PasswordChangedJwtListener())($this->event($this->user(null), ['iat' => 1]));
        $this->addToAssertionCount(1);
    }

    public function testTokenIssuedBeforeChangeIsRejected(): void
    {
        $changedAt = new \DateTimeImmutable('2026-12-02 12:00:00');

        $this->expectException(AuthenticationException::class);
        (new PasswordChangedJwtListener())($this->event($this->user($changedAt), ['iat' => $changedAt->getTimestamp() - 1]));
    }

    public function testTokenIssuedInSameSecondOrLaterIsAccepted(): void
    {
        $changedAt = new \DateTimeImmutable('2026-12-02 12:00:00');
        $listener  = new PasswordChangedJwtListener();

        $listener($this->event($this->user($changedAt), ['iat' => $changedAt->getTimestamp()]));
        $listener($this->event($this->user($changedAt), ['iat' => $changedAt->getTimestamp() + 3600]));
        $this->addToAssertionCount(2);
    }

    public function testTokenWithoutIatIsRejectedOnceAPasswordWasChanged(): void
    {
        $this->expectException(AuthenticationException::class);
        (new PasswordChangedJwtListener())($this->event($this->user(new \DateTimeImmutable()), []));
    }
}
