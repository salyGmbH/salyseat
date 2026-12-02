<?php

declare(strict_types=1);

namespace App\Command;

use App\Messenger\Message\SendGuestWinBackEmail;
use App\Module\Reservation\Domain\Entity\Guest;
use App\Module\Reservation\Domain\Service\GuestUnsubscribeTokenSigner;
use App\Module\Tenant\Infrastructure\Persistence\DoctrineTenantRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Automatische Gäste-Rückgewinnung ("Wir vermissen Sie"): schreibt Gäste an,
 * die länger als der vom Tenant konfigurierte Schwellenwert nicht mehr da
 * waren — nutzt dabei ausschließlich schon vorhandene, denormalisierte
 * Gast-Felder (lastVisitAt, totalReservations), kein neues Domainmodell.
 */
#[AsCommand(
    name: 'app:send-guest-winback-emails',
    description: 'Sendet automatische Rückgewinnungs-Mails an länger inaktive Gäste.',
)]
final class SendGuestWinBackEmailsCommand extends Command
{
    public function __construct(
        private readonly DoctrineTenantRepository $tenants,
        private readonly EntityManagerInterface   $em,
        private readonly MessageBusInterface      $bus,
        private readonly GuestUnsubscribeTokenSigner $signer,
        #[Autowire(param: 'widget_base_url')]
        private readonly string $widgetBaseUrl,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io  = new SymfonyStyle($input, $output);
        $now = new \DateTimeImmutable();
        $sent = 0;

        foreach ($this->tenants->findAll() as $tenant) {
            // Deaktivierte Kunden (z. B. gesperrt durch den Betreiber) bekommen keine
            // automatischen Gäste-Mails mehr — sonst liefe der Versand auf Kosten der
            // Plattform und im Namen des Restaurants weiter.
            if (!$tenant->isActive()) {
                continue;
            }

            $settings = $tenant->getUiSettings() ?? [];
            // Eigener Top-Level-Key statt unter emailSettings — dieselbe Begründung
            // wie bei guestReviewSettings: die "E-Mails"-Seite überschreibt
            // emailSettings beim Speichern komplett (kein Deep-Merge), ein
            // verschachtelter Key dort würde sonst bei jedem Speichern verloren gehen.
            $wb = $settings['guestWinbackSettings'] ?? [];

            if (!($wb['enabled'] ?? false)) {
                continue;
            }

            $inactiveWeeks = max(1, (int) ($wb['inactiveWeeks'] ?? 8));
            $cooldownWeeks = max(1, (int) ($wb['cooldownWeeks'] ?? 8));
            $inactiveSince = $now->modify(sprintf('-%d weeks', $inactiveWeeks));
            $cooldownSince = $now->modify(sprintf('-%d weeks', $cooldownWeeks));

            $guests = $this->em->createQuery(
                'SELECT g FROM App\Module\Reservation\Domain\Entity\Guest g
                 WHERE IDENTITY(g.tenant) = :tenantId
                   AND g.blocked = false
                   AND g.marketingOptOut = false
                   AND g.totalReservations > 0
                   AND g.lastVisitAt IS NOT NULL
                   AND g.lastVisitAt <= :inactiveSince
                   AND (g.lastWinBackEmailSentAt IS NULL OR g.lastWinBackEmailSentAt <= :cooldownSince)',
            )
                ->setParameter('tenantId', $tenant->getId(), UuidType::NAME)
                ->setParameter('inactiveSince', $inactiveSince)
                ->setParameter('cooldownSince', $cooldownSince)
                ->getResult();

            $bookingUrl = rtrim($this->widgetBaseUrl, '/') . '/?key=' . $tenant->getPublicKey();

            /** @var Guest $guest */
            foreach ($guests as $guest) {
                $guestId = $guest->getId()->toRfc4122();
                $unsubscribeUrl = rtrim($this->widgetBaseUrl, '/') . '/abmelden?id=' . $guestId
                    . '&sig=' . $this->signer->sign($guestId)
                    . '&key=' . $tenant->getPublicKey();

                $this->bus->dispatch(new SendGuestWinBackEmail(
                    guestId:    $guestId,
                    guestEmail: $guest->getEmail(),
                    guestName:  $guest->getName(),
                    tenantId:   $tenant->getId()->toRfc4122(),
                    bookingUrl: $bookingUrl,
                    unsubscribeUrl: $unsubscribeUrl,
                ));

                $guest->markWinBackEmailSent($now);
                $sent++;

                $io->writeln(sprintf(
                    '  → Rückgewinnungs-Mail für %s (zuletzt da: %s) an %s',
                    $guest->getName(),
                    $guest->getLastVisitAt()?->format('d.m.Y') ?? '—',
                    $guest->getEmail(),
                ));
            }
        }

        $this->em->flush();
        $io->success(sprintf('%d Rückgewinnungs-Mail(s) in die Queue gestellt.', $sent));

        return Command::SUCCESS;
    }
}
