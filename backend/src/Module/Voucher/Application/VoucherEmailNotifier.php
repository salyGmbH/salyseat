<?php

declare(strict_types=1);

namespace App\Module\Voucher\Application;

use App\Messenger\Message\SendVoucherEmail;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Voucher\Domain\Entity\Voucher;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Verschickt die Bestätigungs-Mail(s) für einen aktivierten Gutschein — an den
 * Empfänger und/oder den Käufer, je nach Voucher::$notifyEmailTo. Wird sowohl
 * beim sofort aktiven (Offline-Zahlung) als auch beim per Stripe-Webhook
 * nachträglich aktivierten Gutschein aufgerufen, deshalb als eigener Service
 * statt Controller-Methode.
 */
final class VoucherEmailNotifier
{
    public function __construct(
        private readonly MessageBusInterface $bus,
    ) {}

    public function notify(Voucher $voucher, Tenant $tenant): void
    {
        $emailTo = $voucher->getNotifyEmailTo();

        if (in_array('recipient', $emailTo, true) && $voucher->getRecipientEmail() !== null) {
            $this->bus->dispatch(new SendVoucherEmail(
                voucherId:     $voucher->getId()->toRfc4122(),
                code:          $voucher->getCode(),
                amount:        $voucher->getAmount(),
                recipientName: $voucher->getRecipientName(),
                toEmail:       $voucher->getRecipientEmail(),
                buyerName:     $voucher->getBuyerName(),
                expiresAt:     $voucher->getExpiresAt()->format('d.m.Y'),
                venueName:     $tenant->getName(),
                tenantId:      $tenant->getId()->toRfc4122(),
                message:       $voucher->getMessage(),
            ));
        }

        $buyerEmail = $voucher->getBuyerEmail();
        if (in_array('buyer', $emailTo, true) && $buyerEmail !== null && $buyerEmail !== $voucher->getRecipientEmail()) {
            $this->bus->dispatch(new SendVoucherEmail(
                voucherId:     $voucher->getId()->toRfc4122(),
                code:          $voucher->getCode(),
                amount:        $voucher->getAmount(),
                recipientName: $voucher->getRecipientName(),
                toEmail:       $buyerEmail,
                buyerName:     $voucher->getBuyerName(),
                expiresAt:     $voucher->getExpiresAt()->format('d.m.Y'),
                venueName:     $tenant->getName(),
                tenantId:      $tenant->getId()->toRfc4122(),
                message:       $voucher->getMessage(),
                headingOverride: 'Deine Bestellbestätigung',
                introLine: sprintf(
                    'Vielen Dank für deinen Kauf bei %s. Hier ist dein Gutschein-Code für %s.',
                    $tenant->getName(),
                    $voucher->getRecipientName(),
                ),
            ));
        }
    }
}
