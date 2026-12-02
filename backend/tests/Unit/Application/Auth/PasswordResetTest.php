<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Auth;

use App\Module\Auth\Application\Command\ChangePassword\ChangePasswordCommand;
use App\Module\Auth\Application\Command\ChangePassword\ChangePasswordHandler;
use App\Module\Auth\Application\Command\RequestPasswordReset\RequestPasswordResetCommand;
use App\Module\Auth\Application\Command\RequestPasswordReset\RequestPasswordResetHandler;
use App\Module\Auth\Application\Command\ResetPassword\ResetPasswordCommand;
use App\Module\Auth\Application\Command\ResetPassword\ResetPasswordHandler;
use App\Module\Auth\Domain\Entity\PasswordResetToken;
use App\Module\Auth\Domain\Repository\PasswordResetTokenRepositoryInterface;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\User\Domain\Entity\User;
use App\Module\User\Domain\Repository\UserRepositoryInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Uid\Uuid;

final class InMemoryTokens implements PasswordResetTokenRepositoryInterface
{
    /** @var array<string, PasswordResetToken> */
    public array $items = [];

    public function save(PasswordResetToken $token): void
    {
        $this->items[$token->getId()->toRfc4122()] = $token;
    }

    public function findByHash(string $tokenHash): ?PasswordResetToken
    {
        foreach ($this->items as $t) {
            $r = new \ReflectionProperty($t, 'tokenHash');
            if ($r->getValue($t) === $tokenHash) {
                return $t;
            }
        }

        return null;
    }

    public function consume(PasswordResetToken $token, \DateTimeImmutable $now): bool
    {
        $key = $token->getId()->toRfc4122();
        if (!isset($this->items[$key]) || $token->isExpired($now)) {
            return false;
        }
        unset($this->items[$key]);

        return true;
    }

    public function deleteAllForUser(User $user): void
    {
        foreach ($this->items as $k => $t) {
            if ($t->getUser() === $user) {
                unset($this->items[$k]);
            }
        }
    }
}

final class InMemoryUsers implements UserRepositoryInterface
{
    /** @var User[] */
    public array $users = [];

    public function findById(Uuid $id): ?User
    {
        return null;
    }

    public function findByEmail(string $email): ?User
    {
        foreach ($this->users as $u) {
            if ($u->getEmail() === $email) {
                return $u;
            }
        }

        return null;
    }

    public function findAllByTenant(Uuid $tenantId): array
    {
        return [];
    }

    public function save(User $user): void
    {
        $this->users[$user->getId()->toRfc4122()] = $user;
    }

    public function remove(User $user): void {}
}

final class PasswordResetTest extends TestCase
{
    private InMemoryTokens $tokens;
    private InMemoryUsers $users;
    private UserPasswordHasherInterface $hasher;
    private User $user;

    protected function setUp(): void
    {
        $this->tokens = new InMemoryTokens();
        $this->users  = new InMemoryUsers();

        $this->hasher = new class implements UserPasswordHasherInterface {
            public function hashPassword(PasswordAuthenticatedUserInterface $user, string $plainPassword): string
            {
                return 'hash:' . $plainPassword;
            }

            public function isPasswordValid(PasswordAuthenticatedUserInterface $user, #[\SensitiveParameter] string $plainPassword): bool
            {
                return $user->getPassword() === 'hash:' . $plainPassword;
            }

            public function needsRehash(PasswordAuthenticatedUserInterface $user): bool
            {
                return false;
            }
        };

        $this->user = new User('chef@restaurant.example');
        $this->user->setTenant(new Tenant('Restaurant', 'restaurant'));
        $this->user->setPassword('hash:altes-passwort');
        $this->users->save($this->user);
    }

    private function request(string $email): ?\App\Module\Auth\Application\Command\RequestPasswordReset\PasswordResetRequest
    {
        return (new RequestPasswordResetHandler($this->users, $this->tokens, new NullLogger()))(
            new RequestPasswordResetCommand($email),
        );
    }

    private function reset(string $plainToken, string $newPassword): void
    {
        (new ResetPasswordHandler($this->users, $this->tokens, $this->hasher, new NullLogger()))(
            new ResetPasswordCommand($plainToken, $newPassword),
        );
    }

    public function testUnknownEmailSendsNothingAndStoresNothing(): void
    {
        self::assertNull($this->request('gibt-es-nicht@example.com'));
        self::assertCount(0, $this->tokens->items);
    }

    public function testRequestStoresOnlyTheHashNeverThePlainToken(): void
    {
        $result = $this->request('chef@restaurant.example');

        self::assertNotNull($result);
        self::assertSame(64, strlen($result->plainToken));
        self::assertCount(1, $this->tokens->items);

        $stored = (new \ReflectionProperty(PasswordResetToken::class, 'tokenHash'))
            ->getValue(array_values($this->tokens->items)[0]);
        self::assertNotSame($result->plainToken, $stored);
        self::assertSame(PasswordResetToken::hash($result->plainToken), $stored);
    }

    public function testPlatformUserWithoutTenantGetsNoResetLink(): void
    {
        $admin = new User('platform@example.com', ['ROLE_SUPER_ADMIN']);
        $admin->setPassword('x');
        $this->users->save($admin);

        self::assertNull($this->request('platform@example.com'));
        self::assertCount(0, $this->tokens->items);
    }

    public function testNewRequestReplacesEarlierLink(): void
    {
        $first  = $this->request('chef@restaurant.example');
        $second = $this->request('chef@restaurant.example');

        self::assertCount(1, $this->tokens->items);
        self::assertNotSame($first->plainToken, $second->plainToken);

        $this->expectException(\DomainException::class);
        $this->reset($first->plainToken, 'ein-neues-passwort');
    }

    public function testResetChangesPasswordAndInvalidatesSessions(): void
    {
        $result = $this->request('chef@restaurant.example');
        self::assertNull($this->user->getPasswordChangedAt());

        $this->reset($result->plainToken, 'ein-neues-passwort');

        self::assertSame('hash:ein-neues-passwort', $this->user->getPassword());
        self::assertNotNull($this->user->getPasswordChangedAt());
        self::assertCount(0, $this->tokens->items);
    }

    public function testLinkCanOnlyBeUsedOnce(): void
    {
        $result = $this->request('chef@restaurant.example');
        $this->reset($result->plainToken, 'ein-neues-passwort');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('ungültig oder abgelaufen');
        $this->reset($result->plainToken, 'noch-ein-passwort1');
    }

    public function testExpiredLinkIsRejected(): void
    {
        [$token, $plain] = PasswordResetToken::issue($this->user, new \DateTimeImmutable('-2 hours'));
        $this->tokens->save($token);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('ungültig oder abgelaufen');
        $this->reset($plain, 'ein-neues-passwort');
    }

    public function testUnknownTokenGivesSameMessageAsExpired(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('ungültig oder abgelaufen');
        $this->reset(str_repeat('a', 64), 'ein-neues-passwort');
    }

    public function testWeakPasswordDoesNotBurnTheLink(): void
    {
        $result = $this->request('chef@restaurant.example');

        try {
            $this->reset($result->plainToken, 'kurz');
            self::fail('Zu kurzes Passwort wurde akzeptiert.');
        } catch (\DomainException) {
        }

        self::assertCount(1, $this->tokens->items);
        $this->reset($result->plainToken, 'ein-langes-passwort');
        self::assertSame('hash:ein-langes-passwort', $this->user->getPassword());
    }

    public function testPasswordEqualToEmailIsRejected(): void
    {
        $result = $this->request('chef@restaurant.example');

        $this->expectException(\DomainException::class);
        $this->reset($result->plainToken, 'CHEF@restaurant.example');
    }

    public function testChangePasswordRequiresCorrectCurrentPassword(): void
    {
        $handler = $this->changeHandler();

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('aktuelle Passwort');
        $handler(new ChangePasswordCommand($this->user, 'falsch', 'ein-neues-passwort'));
    }

    public function testChangePasswordReturnsFreshTokenAndDropsOpenResetLinks(): void
    {
        $this->request('chef@restaurant.example');
        self::assertCount(1, $this->tokens->items);

        $jwt = ($this->changeHandler())(new ChangePasswordCommand($this->user, 'altes-passwort', 'ein-neues-passwort'));

        self::assertSame('neues-jwt', $jwt);
        self::assertSame('hash:ein-neues-passwort', $this->user->getPassword());
        self::assertNotNull($this->user->getPasswordChangedAt());
        self::assertCount(0, $this->tokens->items);
    }

    public function testChangePasswordRejectsUnchangedPassword(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('unterscheiden');
        ($this->changeHandler())(new ChangePasswordCommand($this->user, 'altes-passwort', 'altes-passwort'));
    }

    private function changeHandler(): ChangePasswordHandler
    {
        $jwt = $this->createStub(JWTTokenManagerInterface::class);
        $jwt->method('createFromPayload')->willReturn('neues-jwt');

        return new ChangePasswordHandler($this->users, $this->tokens, $this->hasher, $jwt, new NullLogger());
    }
}
