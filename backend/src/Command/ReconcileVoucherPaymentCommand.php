<?php

declare(strict_types=1);

namespace App\Command;

use App\Module\Payment\Domain\Gateway\PaymentGatewayInterface;
use App\Module\Voucher\Application\VoucherEmailNotifier;
use App\Module\Voucher\Domain\Entity\Voucher;
use App\Module\Voucher\Infrastructure\Persistence\DoctrineVoucherRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sicherheitsnetz für den Gutschein-Kauf-Flow (siehe VoucherController::purchase
 * im Widget-Modul): Gutscheine werden bei Stripe-Zahlung zunächst nur als
 * 'pending_payment' angelegt und erst durch den signaturgeprüften
 * Stripe-Webhook (payment_intent.succeeded) aktiviert. Erreicht der Webhook den
 * Server aus irgendeinem Grund nicht (Netzwerkproblem, Webhook-Endpoint in
 * Stripe falsch/nicht konfiguriert, Downtime während der Zustellung — Stripe
 * versucht es zwar mehrfach, aber nicht unbegrenzt), bleibt ein tatsächlich
 * bezahlter Gutschein sonst dauerhaft 'pending_payment' und der Kunde hat
 * bezahlt, aber keinen nutzbaren Gutschein.
 *
 * Dieses Command fragt den echten Zahlungsstatus direkt bei Stripe ab (nie nur
 * anhand von Client-/Dashboard-Angaben) und aktiviert den Gutschein nur, wenn
 * Stripe den PaymentIntent als 'succeeded' bestätigt — exakt dieselbe Prüfung,
 * die sonst der Webhook durchführt.
 */
#[AsCommand(
    name: 'app:vouchers:reconcile-payment',
    description: 'Aktiviert einen pending_payment-Gutschein nachträglich, wenn Stripe den PaymentIntent als bezahlt bestätigt (Fallback, falls der Webhook den Server nicht erreicht hat).',
)]
final class ReconcileVoucherPaymentCommand extends Command
{
    public function __construct(
        private readonly DoctrineVoucherRepository $vouchers,
        private readonly PaymentGatewayInterface    $payment,
        private readonly EntityManagerInterface     $em,
        private readonly VoucherEmailNotifier        $notifier,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('token', InputArgument::REQUIRED, 'Der Voucher-Token (Voucher::getToken(), z.B. aus der vouchers-Tabelle)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io    = new SymfonyStyle($input, $output);
        $token = $input->getArgument('token');

        $voucher = $this->vouchers->findByToken($token);
        if ($voucher === null) {
            $io->error(sprintf('Kein Gutschein mit Token "%s" gefunden.', $token));
            return Command::FAILURE;
        }

        if ($voucher->getStatus() !== 'pending_payment') {
            $io->note(sprintf(
                'Gutschein %s hat bereits den Status "%s" — keine Aktion nötig.',
                $voucher->getCode(),
                $voucher->getStatus(),
            ));
            return Command::SUCCESS;
        }

        $intentId = $voucher->getPaymentIntentId();
        if ($intentId === null || $intentId === '') {
            $io->error('Für diesen Gutschein wurde noch kein PaymentIntent erzeugt — nichts zu prüfen.');
            return Command::FAILURE;
        }

        $status = $this->payment->retrievePaymentIntentStatus($intentId);
        $io->writeln(sprintf('Stripe-Status für %s: %s', $intentId, $status));

        if ($status !== 'succeeded') {
            $io->warning(sprintf(
                'PaymentIntent ist laut Stripe nicht bezahlt (Status: %s) — Gutschein bleibt pending_payment.',
                $status,
            ));
            return Command::FAILURE;
        }

        if (!$voucher->activateAfterPayment()) {
            $io->note('Gutschein war zwischenzeitlich bereits aktiviert (z.B. durch den Webhook) — keine Aktion nötig.');
            return Command::SUCCESS;
        }

        $this->em->flush();
        $this->notifier->notify($voucher, $voucher->getTenant());

        $io->success(sprintf(
            'Gutschein %s (%.2f €) wurde aktiviert und die Bestätigungs-Mail verschickt.',
            $voucher->getCode(),
            $voucher->getAmount(),
        ));

        return Command::SUCCESS;
    }
}
