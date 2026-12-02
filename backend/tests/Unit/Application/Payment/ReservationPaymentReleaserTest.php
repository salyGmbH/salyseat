<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Payment;

use App\Module\Payment\Application\ReservationPaymentReleaser;
use App\Module\Payment\Domain\Gateway\PaymentGatewayInterface;
use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Venue\Domain\Entity\Venue;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class ReservationPaymentReleaserTest extends TestCase
{
    private function reservation(?string $intent, ?string $status): Reservation
    {
        $r = new Reservation(
            venue:      new Venue(new Tenant('T', 't'), 'Saal', 'restaurant'),
            guestName:  'Max',
            guestEmail: 'max@example.com',
            partySize:  2,
            startsAt:   new \DateTimeImmutable('2026-11-30 19:00:00'),
            endsAt:     new \DateTimeImmutable('2026-11-30 21:00:00'),
        );
        if ($intent !== null) {
            $r->setPaymentIntent($intent, 'manual');
            match ($status) {
                'authorized' => $r->markPaymentAuthorized(),
                'paid'       => $r->markPaymentPaid(),
                'captured'   => $r->markPaymentCaptured(),
                default      => null,
            };
        }

        return $r;
    }

    public function testAuthorizedHoldIsReleased(): void
    {
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::once())->method('releasePayment')->with('pi_1');
        $r = $this->reservation('pi_1', 'authorized');

        (new ReservationPaymentReleaser($gateway, new NullLogger()))->releaseIfHeld($r);

        self::assertSame('released', $r->getPaymentStatus());
    }

    public function testUnpaidPendingIntentIsClosed(): void
    {
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::once())->method('releasePayment')->with('pi_1');
        $r = $this->reservation('pi_1', 'pending');

        (new ReservationPaymentReleaser($gateway, new NullLogger()))->releaseIfHeld($r);

        self::assertSame('released', $r->getPaymentStatus());
    }

    public function testCollectedMoneyIsNeverTouched(): void
    {
        foreach (['paid', 'captured'] as $status) {
            $gateway = $this->createMock(PaymentGatewayInterface::class);
            $gateway->expects(self::never())->method('releasePayment');
            $r = $this->reservation('pi_1', $status);

            (new ReservationPaymentReleaser($gateway, new NullLogger()))->releaseIfHeld($r);

            self::assertSame($status, $r->getPaymentStatus());
        }
    }

    public function testReservationWithoutPaymentIsIgnored(): void
    {
        $gateway = $this->createMock(PaymentGatewayInterface::class);
        $gateway->expects(self::never())->method('releasePayment');

        (new ReservationPaymentReleaser($gateway, new NullLogger()))->releaseIfHeld($this->reservation(null, null));
        $this->addToAssertionCount(1);
    }

    public function testStripeErrorDoesNotBlockTheCancellation(): void
    {
        $gateway = $this->createStub(PaymentGatewayInterface::class);
        $gateway->method('releasePayment')->willThrowException(new \RuntimeException('Stripe down'));
        $r = $this->reservation('pi_1', 'authorized');

        (new ReservationPaymentReleaser($gateway, new NullLogger()))->releaseIfHeld($r);

        self::assertSame('authorized', $r->getPaymentStatus(), 'Status bleibt, damit ein späterer Versuch/Admin es sieht');
    }
}
