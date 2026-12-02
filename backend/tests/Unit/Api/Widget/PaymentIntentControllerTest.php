<?php

declare(strict_types=1);

namespace App\Tests\Unit\Api\Widget;

use App\Api\Controller\Widget\PaymentIntentController;
use App\Module\Payment\Domain\Gateway\PaymentGatewayInterface;
use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Venue\Domain\Entity\Venue;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;

final class PaymentIntentControllerTest extends TestCase
{
    private Tenant $tenant;
    private Reservation $reservation;
    private PaymentGatewayInterface&MockObject $gateway;
    private PaymentIntentController $controller;

    protected function setUp(): void
    {
        $this->tenant = new Tenant('Restaurant', 'restaurant');
        $this->configure([
            'stripeSettings'   => ['publishableKey' => 'pk_test_x'],
            'widgetFunctional' => [
                'noShowSchutzAktiv' => true, 'noShowMode' => 'always', 'noShowBetragCents' => 2000,
                'zahlungAktiv' => true, 'zahlungPflicht' => true, 'zahlungBetragCents' => 500,
            ],
        ]);

        $this->reservation = new Reservation(
            venue:      new Venue($this->tenant, 'Saal', 'restaurant'),
            guestName:  'Max Mustermann',
            guestEmail: 'max@example.com',
            partySize:  2,
            startsAt:   new \DateTimeImmutable('2026-11-30 19:00:00'),
            endsAt:     new \DateTimeImmutable('2026-11-30 21:00:00'),
        );

        $this->gateway = $this->createMock(PaymentGatewayInterface::class);

        $repo = $this->createStub(EntityRepository::class);
        $repo->method('findOneBy')->willReturnCallback(
            fn (array $criteria) => ($criteria['token'] ?? null) === $this->reservation->getToken() ? $this->reservation : null,
        );
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);

        $this->controller = new PaymentIntentController($this->gateway, $em);
        $this->controller->setContainer(new Container());
    }

    private function configure(array $uiSettings): void
    {
        $this->tenant->setUiSettings($uiSettings);
    }

    private function call(array $body = []): array
    {
        $body += ['reservation_token' => $this->reservation->getToken()];
        $response = $this->controller->create(new Request(content: json_encode($body, JSON_THROW_ON_ERROR)));

        return ['status' => $response->getStatusCode(), 'json' => json_decode($response->getContent(), true)];
    }

    // ── Modus & Betrag kommen vom Server ─────────────────────────────────────

    public function testClientCannotPickTheCheaperMode(): void
    {
        // Tenant verlangt No-Show-Schutz (20 €, Kartenreservierung). Der Client behauptet 'charge' (5 €).
        $this->gateway->expects(self::once())->method('createPaymentIntent')
            ->with(self::callback(fn ($v) => $v === 2000), 'eur', self::anything(), self::anything(), false)
            ->willReturn(['intentId' => 'pi_1', 'clientSecret' => 'sec_1']);

        $r = $this->call(['mode' => 'charge']);

        self::assertSame(200, $r['status']);
        self::assertSame(2000, $r['json']['amount_cents']);
    }

    public function testChargeModeWhenOnlyPrepaymentIsRequired(): void
    {
        $this->configure([
            'stripeSettings'   => ['publishableKey' => 'pk_test_x'],
            'widgetFunctional' => ['zahlungAktiv' => true, 'zahlungPflicht' => true, 'zahlungBetragCents' => 500],
        ]);

        $this->gateway->expects(self::once())->method('createPaymentIntent')
            ->with(500, 'eur', self::anything(), self::anything(), true)
            ->willReturn(['intentId' => 'pi_1', 'clientSecret' => 'sec_1']);

        self::assertSame(200, $this->call(['mode' => 'authorize'])['status']);
    }

    public function testNoPaymentWhenNothingIsRequired(): void
    {
        $this->configure(['stripeSettings' => ['publishableKey' => 'pk_test_x'], 'widgetFunctional' => []]);
        $this->gateway->expects(self::never())->method('createPaymentIntent');

        self::assertSame(422, $this->call()['status']);
    }

    public function testNoPaymentWithoutStripeConfigured(): void
    {
        $this->configure(['widgetFunctional' => ['noShowSchutzAktiv' => true]]);
        $this->gateway->expects(self::never())->method('createPaymentIntent');

        self::assertSame(422, $this->call()['status']);
    }

    public function testRiskBasedModeFollowsTheBookingDecision(): void
    {
        $this->configure([
            'stripeSettings'   => ['publishableKey' => 'pk_test_x'],
            'widgetFunctional' => ['noShowSchutzAktiv' => true, 'noShowMode' => 'risk_based', 'noShowBetragCents' => 2000],
        ]);
        $this->gateway->expects(self::never())->method('createPaymentIntent');

        $this->reservation->setDepositRequired(false, 10);
        self::assertSame(422, $this->call()['status'], 'Score unter Schwelle → keine Zahlung');
    }

    public function testRiskBasedModeAuthorizesWhenDepositRequired(): void
    {
        $this->configure([
            'stripeSettings'   => ['publishableKey' => 'pk_test_x'],
            'widgetFunctional' => ['noShowSchutzAktiv' => true, 'noShowMode' => 'risk_based', 'noShowBetragCents' => 2000],
        ]);
        $this->reservation->setDepositRequired(true, 80);
        $this->gateway->expects(self::once())->method('createPaymentIntent')
            ->willReturn(['intentId' => 'pi_1', 'clientSecret' => 'sec_1']);

        self::assertSame(200, $this->call()['status']);
    }

    // ── Statusprüfungen ──────────────────────────────────────────────────────

    public function testStatusStaysPendingUntilCardIsConfirmed(): void
    {
        $this->gateway->method('createPaymentIntent')->willReturn(['intentId' => 'pi_1', 'clientSecret' => 'sec_1']);

        $this->call(); // No-Show-Schutz → manuelle Erfassung

        self::assertSame('pi_1', $this->reservation->getPaymentIntentId());
        self::assertSame('manual', $this->reservation->getPaymentCaptureMethod());
        self::assertSame('pending', $this->reservation->getPaymentStatus(), 'authorized darf erst der Webhook setzen');
    }

    public function testCancelledReservationGetsNoIntent(): void
    {
        $this->reservation->cancel();
        $this->gateway->expects(self::never())->method('createPaymentIntent');

        self::assertSame(409, $this->call()['status']);
    }

    public function testAlreadyPaidReservationCannotPayTwice(): void
    {
        $this->reservation->setPaymentIntent('pi_old', 'automatic');
        $this->reservation->markPaymentPaid();
        $this->gateway->expects(self::never())->method('createPaymentIntent');

        self::assertSame(409, $this->call()['status']);
    }

    public function testUnknownTokenIs404(): void
    {
        self::assertSame(404, $this->call(['reservation_token' => 'gibt-es-nicht'])['status']);
    }

    // ── Wiederverwendung des bestehenden Intents ─────────────────────────────

    public function testOpenMatchingIntentIsReusedInsteadOfCreatingANewOne(): void
    {
        $this->reservation->setPaymentIntent('pi_open', 'manual');
        $this->gateway->method('retrievePaymentIntent')->with('pi_open')->willReturn([
            'status' => 'requires_payment_method', 'clientSecret' => 'sec_open', 'amountCents' => 2000, 'captureMethod' => 'manual',
        ]);
        $this->gateway->expects(self::never())->method('createPaymentIntent');

        $r = $this->call();

        self::assertSame(200, $r['status']);
        self::assertSame('sec_open', $r['json']['client_secret']);
        self::assertSame('pi_open', $this->reservation->getPaymentIntentId(), 'Intent-ID darf nicht überschrieben werden');
    }

    public function testIntentThatWasPaidBehindOurBackIsDetected(): void
    {
        $this->reservation->setPaymentIntent('pi_paid', 'manual');
        $this->gateway->method('retrievePaymentIntent')->willReturn([
            'status' => 'requires_capture', 'clientSecret' => 's', 'amountCents' => 2000, 'captureMethod' => 'manual',
        ]);
        $this->gateway->expects(self::never())->method('createPaymentIntent');

        self::assertSame(409, $this->call()['status']);
        self::assertSame('authorized', $this->reservation->getPaymentStatus(), 'verpasster Webhook wird nachgezogen');
    }

    public function testSucceededIntentMarksPaid(): void
    {
        $this->reservation->setPaymentIntent('pi_done', 'automatic');
        $this->gateway->method('retrievePaymentIntent')->willReturn([
            'status' => 'succeeded', 'clientSecret' => 's', 'amountCents' => 500, 'captureMethod' => 'automatic',
        ]);

        self::assertSame(409, $this->call()['status']);
        self::assertSame('paid', $this->reservation->getPaymentStatus());
    }

    public function testProcessingIntentIsNotDuplicated(): void
    {
        $this->reservation->setPaymentIntent('pi_proc', 'manual');
        $this->gateway->method('retrievePaymentIntent')->willReturn([
            'status' => 'processing', 'clientSecret' => 's', 'amountCents' => 2000, 'captureMethod' => 'manual',
        ]);
        $this->gateway->expects(self::never())->method('createPaymentIntent');

        self::assertSame(409, $this->call()['status']);
    }

    public function testStaleOpenIntentWithWrongAmountIsClosedAndReplaced(): void
    {
        $this->reservation->setPaymentIntent('pi_stale', 'manual');
        $this->gateway->method('retrievePaymentIntent')->willReturn([
            'status' => 'requires_payment_method', 'clientSecret' => 'sec_old', 'amountCents' => 1000, 'captureMethod' => 'manual',
        ]);
        $this->gateway->expects(self::once())->method('releasePayment')->with('pi_stale');
        $this->gateway->expects(self::once())->method('createPaymentIntent')
            ->willReturn(['intentId' => 'pi_new', 'clientSecret' => 'sec_new']);

        $r = $this->call();

        self::assertSame('sec_new', $r['json']['client_secret']);
        self::assertSame('pi_new', $this->reservation->getPaymentIntentId());
    }

    public function testCanceledIntentIsReplaced(): void
    {
        $this->reservation->setPaymentIntent('pi_canceled', 'manual');
        $this->gateway->method('retrievePaymentIntent')->willReturn([
            'status' => 'canceled', 'clientSecret' => null, 'amountCents' => 2000, 'captureMethod' => 'manual',
        ]);
        $this->gateway->expects(self::once())->method('createPaymentIntent')
            ->willReturn(['intentId' => 'pi_new', 'clientSecret' => 'sec_new']);

        self::assertSame(200, $this->call()['status']);
    }
}
