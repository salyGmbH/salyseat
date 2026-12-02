<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Security;

use App\Api\Controller\Admin\GuestReviewController;
use App\Api\Controller\Admin\NotizenController;
use App\Api\Controller\Admin\PmsGuestController;
use App\Api\Controller\Admin\ShiftPlanController;
use App\Api\Controller\Admin\StatisticsController;
use App\Api\Controller\Admin\VoucherController;
use App\Api\Controller\Admin\WhatsAppConfigController;
use App\Api\Security\Attribute\RequiresAddon;
use App\Api\Security\Attribute\RequiresPlanFeature;
use App\Api\Security\EntitlementSubscriber;
use App\Module\Tenant\Application\TenantEntitlements;
use App\Module\Tenant\Domain\Entity\AddOn;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Tenant\Domain\Exception\FeatureNotIncludedException;
use App\Module\Tenant\Domain\Repository\AddOnRepositoryInterface;
use App\Module\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[RequiresAddon('vouchers')]
final class FakeAddonController
{
    public function index(): JsonResponse { return new JsonResponse(['ok' => true]); }
}

final class FakeMethodController
{
    #[RequiresPlanFeature('statistiken')]
    public function stats(): JsonResponse { return new JsonResponse(['ok' => true]); }

    public function open(): JsonResponse { return new JsonResponse(['ok' => true]); }
}

final class EntitlementSubscriberTest extends TestCase
{
    private function subscriber(?User $user): EntitlementSubscriber
    {
        $repo = $this->createStub(AddOnRepositoryInterface::class);
        $repo->method('findAll')->willReturn([]);

        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return new EntitlementSubscriber($security, new TenantEntitlements($repo));
    }

    private function user(string $plan, array $addons = []): User
    {
        $tenant = new Tenant('Restaurant', 'restaurant');
        $tenant->upgradePlan($plan);
        $tenant->setUiSettings(['addons' => $addons]);
        $u = new User('chef@example.com');
        $u->setTenant($tenant);

        return $u;
    }

    private function event(object $controller, string $method): ControllerEvent
    {
        return new ControllerEvent(
            $this->createStub(HttpKernelInterface::class),
            [$controller, $method],
            new Request(),
            HttpKernelInterface::MAIN_REQUEST,
        );
    }

    /** @return array{status: int, json: array<string, mixed>}|null null = Controller unverändert */
    private function dispatchTo(?User $user, object $controller, string $method): ?array
    {
        $event = $this->event($controller, $method);
        $original = $event->getController();
        $this->subscriber($user)->onController($event);

        if ($event->getController() === $original) {
            return null;
        }
        $response = ($event->getController())();

        return ['status' => $response->getStatusCode(), 'json' => json_decode($response->getContent(), true)];
    }

    public function testMissingAddonIsAnswered403WithDetails(): void
    {
        $r = $this->dispatchTo($this->user('maitre'), new FakeAddonController(), 'index');

        self::assertSame(403, $r['status']);
        self::assertSame('feature_not_included', $r['json']['code']);
        self::assertSame('vouchers', $r['json']['addon']);
        self::assertSame('Diese Funktion ist in deinem Abo nicht enthalten.', $r['json']['error']);
    }

    public function testBookedAddonPasses(): void
    {
        self::assertNull($this->dispatchTo($this->user('tisch', ['vouchers']), new FakeAddonController(), 'index'));
    }

    public function testMethodLevelPlanFeatureIsEnforced(): void
    {
        $blocked = $this->dispatchTo($this->user('tisch'), new FakeMethodController(), 'stats');
        self::assertSame(403, $blocked['status']);
        self::assertSame('statistiken', $blocked['json']['feature']);

        self::assertNull($this->dispatchTo($this->user('menu'), new FakeMethodController(), 'stats'));
    }

    public function testUnannotatedMethodsAreNeverBlocked(): void
    {
        self::assertNull($this->dispatchTo($this->user('tisch'), new FakeMethodController(), 'open'));
    }

    public function testUsersWithoutTenantAreNotJudgedHere(): void
    {
        self::assertNull($this->dispatchTo(new User('platform@example.com', ['ROLE_PLATFORM_ADMIN']), new FakeAddonController(), 'index'));
        self::assertNull($this->dispatchTo(null, new FakeAddonController(), 'index'));
    }

    public function testExceptionFromHandlersBecomes403(): void
    {
        $event = new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            new Request(),
            HttpKernelInterface::MAIN_REQUEST,
            new FeatureNotIncludedException('addon', 'packages'),
        );

        $this->subscriber(null)->onException($event);

        self::assertSame(403, $event->getResponse()?->getStatusCode());
        self::assertSame('packages', json_decode($event->getResponse()->getContent(), true)['addon']);
    }

    public function testOtherExceptionsAreLeftAlone(): void
    {
        $event = new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            new Request(),
            HttpKernelInterface::MAIN_REQUEST,
            new \RuntimeException('etwas anderes'),
        );

        $this->subscriber(null)->onException($event);

        self::assertFalse($event->hasResponse());
    }

    /**
     * Regressionsnetz: die bezahlten Bereiche müssen serverseitig gesperrt BLEIBEN. Wer eine
     * dieser Attribute entfernt, öffnet die Funktion für alle Tarife.
     */
    public function testPaidAdminAreasStayProtected(): void
    {
        $expected = [
            ShiftPlanController::class       => [RequiresAddon::class,       'key',     'schichtplan'],
            VoucherController::class         => [RequiresAddon::class,       'key',     'vouchers'],
            PmsGuestController::class        => [RequiresAddon::class,       'key',     'pms'],
            WhatsAppConfigController::class  => [RequiresAddon::class,       'key',     'whatsapp'],
            StatisticsController::class      => [RequiresPlanFeature::class, 'feature', 'statistiken'],
            NotizenController::class         => [RequiresPlanFeature::class, 'feature', 'notizen'],
            GuestReviewController::class     => [RequiresPlanFeature::class, 'feature', 'bewertungen'],
        ];

        foreach ($expected as $controller => [$attributeClass, $property, $value]) {
            $attrs = (new \ReflectionClass($controller))->getAttributes($attributeClass);
            self::assertCount(1, $attrs, "$controller hat keine Abo-Sperre mehr ($attributeClass)");
            self::assertSame($value, $attrs[0]->newInstance()->$property, "$controller sperrt die falsche Funktion");
        }
    }
}
