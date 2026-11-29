<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Voucher;

use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Voucher\Domain\Entity\Voucher;
use PHPUnit\Framework\TestCase;

/**
 * Deckt die Domain-Regeln ab, die im Zuge des Gutschein-Security-Fixes neu
 * hinzugekommen sind: der pending_payment-Status darf nur über den
 * Stripe-Webhook (activateAfterPayment) verlassen werden, nie direkt, und
 * darf kein zweites Mal aktivieren/kein zweites Mal eine Mail auslösen.
 */
final class VoucherTest extends TestCase
{
    private function makeVoucher(float $amount = 50.0): Voucher
    {
        $tenant = new Tenant('Testrestaurant', 'testrestaurant');

        return new Voucher(
            $tenant,
            'LYDR-TEST-0001',
            $amount,
            'Max Mustermann',
            'Erika Musterfrau',
            new \DateTimeImmutable('+3 years'),
        );
    }

    public function testNewVoucherIsActiveByDefault(): void
    {
        $voucher = $this->makeVoucher();

        self::assertSame('active', $voucher->getStatus());
    }

    public function testMarkPendingPaymentSetsStatusAndToken(): void
    {
        $voucher = $this->makeVoucher();

        $voucher->markPendingPayment('sometoken123');

        self::assertSame('pending_payment', $voucher->getStatus());
        self::assertSame('sometoken123', $voucher->getToken());
    }

    public function testActivateAfterPaymentTransitionsPendingToActive(): void
    {
        $voucher = $this->makeVoucher();
        $voucher->markPendingPayment('sometoken123');

        $result = $voucher->activateAfterPayment();

        self::assertTrue($result);
        self::assertSame('active', $voucher->getStatus());
    }

    /**
     * Stripe kann denselben payment_intent.succeeded-Webhook laut Dokumentation
     * mehrfach zustellen. Ohne diese Idempotenz würde eine zweite Zustellung eine
     * zweite Bestätigungs-Mail auslösen (siehe StripeWebhookController::handleVoucherSucceeded,
     * das nur bei true erneut die Mail verschickt).
     */
    public function testActivateAfterPaymentIsIdempotent(): void
    {
        $voucher = $this->makeVoucher();
        $voucher->markPendingPayment('sometoken123');

        self::assertTrue($voucher->activateAfterPayment());
        self::assertFalse($voucher->activateAfterPayment());
        self::assertSame('active', $voucher->getStatus());
    }

    public function testActivateAfterPaymentDoesNothingForAlreadyActiveVoucher(): void
    {
        $voucher = $this->makeVoucher();

        self::assertFalse($voucher->activateAfterPayment());
        self::assertSame('active', $voucher->getStatus());
    }

    public function testRedeemPartialReducesRemainingAmountAndKeepsActive(): void
    {
        $voucher = $this->makeVoucher(50.0);

        $voucher->redeemPartial(20.0);

        self::assertSame(30.0, $voucher->getRemainingAmount());
        self::assertSame('active', $voucher->getStatus());
    }

    public function testRedeemPartialMarksVoucherRedeemedWhenFullyUsed(): void
    {
        $voucher = $this->makeVoucher(50.0);

        $voucher->redeemPartial(50.0);

        self::assertSame(0.0, $voucher->getRemainingAmount());
        self::assertSame('redeemed', $voucher->getStatus());
    }

    public function testRedeemPartialRejectsAmountAboveRemainingBalance(): void
    {
        $voucher = $this->makeVoucher(50.0);
        $voucher->redeemPartial(40.0);

        $this->expectException(\DomainException::class);
        $voucher->redeemPartial(20.0); // nur noch 10€ übrig
    }

    public function testRedeemPartialRejectsZeroOrNegativeAmount(): void
    {
        $voucher = $this->makeVoucher(50.0);

        $this->expectException(\DomainException::class);
        $voucher->redeemPartial(0.0);
    }

    public function testSetNotifyEmailToDefaultsToRecipientWhenEmpty(): void
    {
        $voucher = $this->makeVoucher();

        $voucher->setNotifyEmailTo([]);

        self::assertSame(['recipient'], $voucher->getNotifyEmailTo());
    }

    public function testSetNotifyEmailToFiltersUnknownValues(): void
    {
        $voucher = $this->makeVoucher();

        $voucher->setNotifyEmailTo(['recipient', 'buyer', 'something-else']);

        self::assertSame(['recipient', 'buyer'], $voucher->getNotifyEmailTo());
    }
}
