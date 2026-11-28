<?php

declare(strict_types=1);

namespace App\Messenger\Handler;

use App\Messenger\Message\SendConfirmationEmail;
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
final class SendConfirmationEmailHandler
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
        #[Autowire(param: 'widget_base_url')]
        private readonly string $widgetBaseUrl,
    ) {}

    public function __invoke(SendConfirmationEmail $message): void
    {
        $s      = $message->tenantId !== '' ? $this->settings->getForTenant($message->tenantId) : $this->settings->defaults();
        $policy = $s['policy'];

        // Kalender-Export ("Zum Kalender hinzufügen") — Entities separat laden
        // statt zusätzliche Felder auf die Message zu packen, da IcsFeedGenerator
        // ohnehin Tenant + Reservation als Objekte braucht (Venue-Timezone etc.).
        // Rein additiv: schlägt das Nachladen fehl, wird die Mail trotzdem ohne
        // Kalender-Block verschickt statt komplett zu scheitern.
        $reservation  = $this->reservations->findById(Uuid::fromString($message->reservationId));
        $tenant       = $message->tenantId !== '' ? $this->tenants->findById(Uuid::fromString($message->tenantId)) : null;
        $calendarLinks = null;
        $icsContent    = null;
        if ($reservation !== null && $tenant !== null) {
            $calendarLinks = [
                'google_url'  => $this->calendarLinks->googleUrl($reservation),
                'outlook_url' => $this->calendarLinks->outlookUrl($reservation),
                // Apple hat kein Web-Deeplink-Schema wie Google/Outlook — der
                // Klick auf einen normalen https-Link mit text/calendar-Response
                // öffnet in Apple Mail/iOS aber ebenso direkt den "Hinzufügen"-
                // Dialog, s. ReservationController::calendarIcs().
                'apple_url'   => rtrim($this->backendPublicUrl, '/')
                    . '/api/v1/widget/reservations/' . $message->reservationToken . '/calendar.ics',
            ];
            $icsContent = $this->icsGenerator->generate($tenant, [$reservation]);
        }

        $html = $this->twig->render('email/reservation_confirmed.html.twig', [
            'guest_name'       => $message->guestName,
            'guest_first_name' => $message->guestFirstName,
            'occasion'         => $message->occasion,
            'venue_name'  => $message->venueName,
            'starts_at'   => $message->startsAt,
            'party_size'  => $message->partySize,
            // War fest auf https://widget.salyseat.io/cancel/{token} verdrahtet —
            // diese Route existiert im Widget gar nicht (nur '', 'gutschein',
            // 'bewertung'), der Link lief ins Leere. Jetzt wie beim Bewertungs-
            // Link über widget_base_url + die neue /stornieren-Seite. `key`
            // (Tenant-Public-Key) zusätzlich mit übergeben, damit die Storno-
            // Seite das Tenant-Widget-Design laden und anwenden kann (siehe
            // StornierenComponent) — ohne key liefe sie auf den :root-Fallback-
            // Farben statt der echten Restaurant-Optik.
            'cancel_url'  => rtrim($this->widgetBaseUrl, '/') . '/stornieren?token=' . $message->reservationToken
                . ($tenant !== null ? '&key=' . $tenant->getPublicKey() : ''),
            'change_deadline_text' => $policy['onlineAenderungen']
                ? 'Änderungen möglich bis ' . $this->formatMinutenPolicy($policy['onlineAenderungenMinuten']) . ' vor der Reservierung.'
                : null,
            'cancel_deadline_text' => $policy['onlineStornierung']
                ? 'Stornierung möglich bis ' . $this->formatMinutenPolicy($policy['onlineStornierungMinuten']) . ' vor der Reservierung.'
                : null,
            'mail_content'   => $s['content']['confirmation'],
            'design'         => $s['design'],
            'social'         => $s['social'],
            'header_image'   => $s['headerImage'],
            'calendar_links' => $calendarLinks,
        ]);

        $email = (new Email())
            ->from($this->mailerSender)
            ->to($message->guestEmail)
            ->subject(sprintf('Ihre Reservierung bei %s ist bestätigt', $message->venueName))
            ->html($html);

        // .ics-Anhang — Apple Mail/Outlook Desktop bieten dafür automatisch
        // "Zum Kalender hinzufügen" an; die Google-/Outlook-Web-Links oben im
        // Mailtext decken die Fälle ab, in denen der Mail-Client Anhänge nicht
        // selbst als Kalendertermin erkennt (z. B. Gmail Webmail).
        if ($icsContent !== null) {
            $email->attach($icsContent, 'reservierung.ics', 'text/calendar');
        }

        foreach ($s['attachments'] as $att) {
            if (empty($att['assignedMails']['confirmation'])) continue;
            $path = $this->publicDir . $att['url'];
            if (is_file($path)) {
                $email->attachFromPath($path, $att['name'] ?? basename($path));
            }
        }

        try {
            $this->mailer->send($email);
            $this->logger->info('Bestätigungsmail gesendet', [
                'reservation_id' => $message->reservationId,
                'to'             => $message->guestEmail,
                'venue'          => $message->venueName,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Bestätigungsmail fehlgeschlagen', [
                'reservation_id' => $message->reservationId,
                'to'             => $message->guestEmail,
                'error'          => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /** Formatiert Minuten wie im Widget: "45 Min." / "2 Std." / "2 Std. 30 Min." */
    private function formatMinutenPolicy(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes . ' Min.';
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return $m === 0 ? $h . ' Std.' : $h . ' Std. ' . $m . ' Min.';
    }
}
