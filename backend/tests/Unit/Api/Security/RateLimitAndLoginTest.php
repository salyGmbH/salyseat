<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Security;

use App\Api\Controller\Auth\LoginController;
use App\Api\Security\PublicRateLimitSubscriber;
use App\Api\Security\TenantActiveUserChecker;
use App\Module\Auth\Application\Command\Login\LoginHandler;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\User\Domain\Entity\User;
use App\Module\User\Domain\Repository\UserRepositoryInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Validator\Validation;

final class RateLimitAndLoginTest extends TestCase
{
    private function limiter(int $limit): RateLimiterFactory
    {
        return new RateLimiterFactory(
            ['id' => 't' . $limit, 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '1 hour'],
            new InMemoryStorage(),
        );
    }

    private function subscriber(int $bookingLimit = 2): PublicRateLimitSubscriber
    {
        return new PublicRateLimitSubscriber(
            loginIpLimiter:               $this->limiter(3),
            widgetBookingLimiter:         $this->limiter($bookingLimit),
            widgetVoucherPurchaseLimiter: $this->limiter(1),
            widgetPaymentIntentLimiter:   $this->limiter(1),
        );
    }

    private function eventFor(string $route, string $ip = '203.0.113.7'): RequestEvent
    {
        $request = Request::create('/x', 'POST', server: ['REMOTE_ADDR' => $ip]);
        $request->attributes->set('_route', $route);

        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }

    // ── Öffentliche Endpunkte ────────────────────────────────────────────────

    public function testBookingIsLimitedPerIpAfterLimitReached(): void
    {
        $sub = $this->subscriber(bookingLimit: 2);

        foreach ([1, 2] as $attempt) {
            $event = $this->eventFor('widget_reservation_create');
            $sub->onRequest($event);
            self::assertFalse($event->hasResponse(), "Anfrage $attempt muss durchgehen");
        }

        $event = $this->eventFor('widget_reservation_create');
        $sub->onRequest($event);

        self::assertTrue($event->hasResponse());
        self::assertSame(429, $event->getResponse()->getStatusCode());
        self::assertGreaterThan(0, (int) $event->getResponse()->headers->get('Retry-After'));
        self::assertStringContainsString('Zu viele Anfragen', $event->getResponse()->getContent());
    }

    public function testDifferentIpsAreCountedSeparately(): void
    {
        $sub = $this->subscriber(bookingLimit: 1);

        $sub->onRequest($this->eventFor('widget_reservation_create', '203.0.113.1'));
        $other = $this->eventFor('widget_reservation_create', '203.0.113.2');
        $sub->onRequest($other);

        self::assertFalse($other->hasResponse());
    }

    public function testWaitlistSharesTheBookingLimiter(): void
    {
        $sub = $this->subscriber(bookingLimit: 1);
        $sub->onRequest($this->eventFor('widget_reservation_create'));

        $event = $this->eventFor('widget_waitlist_join');
        $sub->onRequest($event);

        self::assertSame(429, $event->getResponse()?->getStatusCode());
    }

    public function testUnlistedRoutesAreNeverLimited(): void
    {
        $sub = $this->subscriber();

        for ($i = 0; $i < 50; $i++) {
            $event = $this->eventFor('widget_availability_slots');
            $sub->onRequest($event);
            self::assertFalse($event->hasResponse());
        }
    }

    // ── Login ────────────────────────────────────────────────────────────────

    /** @return array{0: LoginController, 1: UserPasswordHasherInterface, 2: UserRepositoryInterface} */
    private function loginController(?User $user, bool $passwordValid, int $accountLimit = 5): array
    {
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByEmail')->willReturn($user);

        $hasher = $this->createMock(UserPasswordHasherInterface::class);
        $hasher->method('isPasswordValid')->willReturn($passwordValid);

        $jwt = $this->createStub(JWTTokenManagerInterface::class);
        $jwt->method('createFromPayload')->willReturn('jwt-token');

        $controller = new LoginController(
            new LoginHandler($users, $hasher, $jwt),
            Validation::createValidator(),
            $this->limiter($accountLimit),
        );
        $controller->setContainer(new Container());

        return [$controller, $hasher, $users];
    }

    private function loginRequest(string $email = 'chef@example.com', string $password = 'geheim123', string $ip = '198.51.100.9'): Request
    {
        return Request::create('/login', 'POST', server: ['REMOTE_ADDR' => $ip], content: json_encode(['email' => $email, 'password' => $password], JSON_THROW_ON_ERROR));
    }

    public function testLoginIsBlockedAfterTooManyFailedAttemptsForSameAccountAndIp(): void
    {
        [$controller] = $this->loginController(new User('chef@example.com'), passwordValid: false, accountLimit: 3);

        for ($i = 0; $i < 3; $i++) {
            self::assertSame(401, $controller->login($this->loginRequest())->getStatusCode());
        }

        $blocked = $controller->login($this->loginRequest());
        self::assertSame(429, $blocked->getStatusCode());
        self::assertNotEmpty($blocked->headers->get('Retry-After'));
    }

    public function testAttackerFromOtherIpCannotLockOutTheRealUser(): void
    {
        [$controller] = $this->loginController(new User('chef@example.com'), passwordValid: false, accountLimit: 2);

        // Angreifer sperrt (Konto + seine IP) …
        $controller->login($this->loginRequest(ip: '203.0.113.66'));
        $controller->login($this->loginRequest(ip: '203.0.113.66'));
        self::assertSame(429, $controller->login($this->loginRequest(ip: '203.0.113.66'))->getStatusCode());

        // … der echte Nutzer von seiner IP ist davon nicht betroffen.
        self::assertSame(401, $controller->login($this->loginRequest(ip: '198.51.100.9'))->getStatusCode());
    }

    public function testSuccessfulLoginResetsTheFailureCounter(): void
    {
        $user = new User('chef@example.com');
        [$controller, $hasher] = $this->loginController($user, passwordValid: false, accountLimit: 3);

        $controller->login($this->loginRequest());
        $controller->login($this->loginRequest());

        // Passwort stimmt jetzt → Erfolg setzt den Zähler zurück.
        $hasher2 = $this->createStub(UserPasswordHasherInterface::class);
        $hasher2->method('isPasswordValid')->willReturn(true);
        $users = $this->createStub(UserRepositoryInterface::class);
        $users->method('findByEmail')->willReturn($user);
        $jwt = $this->createStub(JWTTokenManagerInterface::class);
        $jwt->method('createFromPayload')->willReturn('jwt-token');
        $limiter = $this->limiter(3);

        $ok = new LoginController(new LoginHandler($users, $hasher2, $jwt), Validation::createValidator(), $limiter);
        $ok->setContainer(new Container());
        self::assertSame(200, $ok->login($this->loginRequest())->getStatusCode());
        $ok->login($this->loginRequest());
        $ok->login($this->loginRequest());
        self::assertSame(200, $ok->login($this->loginRequest())->getStatusCode(), 'Zähler muss nach Erfolg neu beginnen');
    }

    public function testUnknownEmailStillPaysHashingCostAndReturns401(): void
    {
        [$controller, $hasher] = $this->loginController(null, passwordValid: false);

        $hasher->expects(self::once())->method('hashPassword');

        self::assertSame(401, $controller->login($this->loginRequest('niemand@example.com'))->getStatusCode());
    }

    public function testDeactivatedTenantCannotLogInEvenWithCorrectPassword(): void
    {
        $tenant = new Tenant('Gesperrt GmbH', 'gesperrt');
        $tenant->suspend();
        $user = new User('chef@example.com');
        $user->setTenant($tenant);

        [$controller] = $this->loginController($user, passwordValid: true);

        $response = $controller->login($this->loginRequest());

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('deaktiviert', $response->getContent());
        self::assertStringNotContainsString('jwt-token', $response->getContent());
    }

    public function testActiveTenantCanLogIn(): void
    {
        $user = new User('chef@example.com');
        $user->setTenant(new Tenant('Aktiv GmbH', 'aktiv'));

        [$controller] = $this->loginController($user, passwordValid: true);

        self::assertSame(200, $controller->login($this->loginRequest())->getStatusCode());
    }

    // ── Bereits ausgestellte Tokens ──────────────────────────────────────────

    public function testUserCheckerRejectsUsersOfDeactivatedTenant(): void
    {
        $tenant = new Tenant('Gesperrt GmbH', 'gesperrt');
        $tenant->suspend();
        $user = new User('chef@example.com');
        $user->setTenant($tenant);

        $this->expectException(CustomUserMessageAccountStatusException::class);
        (new TenantActiveUserChecker())->checkPreAuth($user);
    }

    public function testUserCheckerAllowsActiveTenantAndPlatformAdmins(): void
    {
        $active = new User('a@example.com');
        $active->setTenant(new Tenant('Aktiv', 'aktiv'));
        $platform = new User('p@example.com', ['ROLE_PLATFORM_ADMIN']);

        $checker = new TenantActiveUserChecker();
        $checker->checkPreAuth($active);
        $checker->checkPreAuth($platform);

        $this->addToAssertionCount(1);
    }
}
