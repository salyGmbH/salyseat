<?php

declare(strict_types=1);

namespace App\Messenger\Handler;

use App\Messenger\Message\SendReminderEmail;
use App\Messenger\Service\TenantEmailSettingsProvider;
use App\Module\Calendar\Application\GuestCalendarLinkBuilder;
use App\Module\Calendar\Application\IcsFeedGenerator;
use App\Module\Reservation\Domain\Repository\ReservationRepositoryInterface;
use App\Module\Tenant\Infrastructure\Persistence\DoctrineTenantRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

#[AsMessageHandler]
final class SendReminderEmailHandler
{
    public function __construct(
        private readonly MailerInterface              $mailer,
        private readonly Environment                 $twig,
        private readonly TenantEmailSettingsProvider $settings,
        private readonly LoggerInterface             $logger,
        private readonly string                      $mailerSender,
        private readonly string                      $publicDir,
        private readonly ReservationRepositoryInterface $reservations,
        private readonly DoctrineTenantRepository       $tenants,
        private readonly IcsFeedGenerator               $icsGenerator,
        private readonly GuestCalendarLinkBuilder        $calendarLinks,
        #[Autowire(param: 'backend_public_url')]
        private readonly string $backendPublicUrl,
    ) {}

    public function __invoke(SendReminderEmail $message): void
    {
        $s = $message->tenantId !== '' ? $this->settings->getForTenant($message->tenantId) : $this->settings->defaults();

        // Kalender-Export ("Zum Kalender hinzufügen") — analog zu
        // SendConfirmationEmailHandler. Rein additiv: schlägt das Nachladen
        // fehl, geht die Erinnerung trotzdem ohne Kalender-Block raus.
        $reservation   = $this->reservations->findById(Uuid::fromString($message->reservationId));
        $tenant        = $message->tenantId !== '' ? $this->tenants->findById(Uuid::fromString($message->tenantId)) : null;
        $calendarLinks = null;
        $icsContent    = null;
        if ($reservation !== null && $tenant !== null) {
            $calendarLinks = [
                'google_url'  => $this->calendarLinks->googleUrl($reservation),
                'outlook_url' => $this->calendarLinks->outlookUrl($reservation),
                'apple_url'   => rtrim($this->backendPublicUrl, '/')
                    . '/api/v1/widget/reservations/' . $reservation->getToken() . '/calendar.ics',
            ];
            $icsContent = $this->icsGenerator->generate($tenant, [$reservation]);
        }

        $html = $this->twig->render('email/reservation_reminder.html.twig', [
            'guest_name'       => $message->guestName,
            'guest_first_name' => $message->guestFirstName,
            'occasion'         => $message->occasion,
            'venue_name'     => $message->venueName,
            'starts_at'      => $message->startsAt,
            'party_size'     => $message->partySize ?? '—',
            'mail_content'   => $s['content']['reminder'],
            'design'         => $s['design'],
            'social'         => $s['social'],
            'header_image'   => $s['headerImage'],
            'calendar_links' => $calendarLinks,
        ]);

        $email = (new Email())
            ->from($this->mailerSender)
            ->to($message->guestEmail)
            ->subject(sprintf('Erinnerung an Ihre Reservierung bei %s', $message->venueName))
            ->html($html);

        if ($icsContent !== null) {
            $email->attach($icsContent, 'reservierung.ics', 'text/calendar');
        }

        foreach ($s['attachments'] as $att) {
            if (empty($att['assignedMails']['reminder'])) continue;
            $path = $this->publicDir . $att['url'];
            if (is_file($path)) {
                $email->attachFromPath($path, $att['name'] ?? basename($path));
            }
        }

        try {
            $this->mailer->send($email);
            $this->logger->info('Erinnerungsmail gesendet', [
                'reservation_id' => $message->reservationId,
                'to'             => $message->guestEmail,
                'venue'          => $message->venueName,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Erinnerungsmail fehlgeschlagen', [
                'reservation_id' => $message->reservationId,
                'to'             => $message->guestEmail,
                'error'          => $e->getMessage(),
            ]);
            throw $e;
        }
    }
}
