<?php

declare(strict_types=1);

namespace App\Messenger\Handler;

use App\Messenger\Message\SendGuestWinBackEmail;
use App\Messenger\Service\TenantEmailSettingsProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;
use Twig\Environment;

#[AsMessageHandler]
final class SendGuestWinBackEmailHandler
{
    public function __construct(
        private readonly MailerInterface             $mailer,
        private readonly Environment                 $twig,
        private readonly TenantEmailSettingsProvider $settings,
        private readonly LoggerInterface              $logger,
        private readonly string                       $mailerSender,
    ) {}

    public function __invoke(SendGuestWinBackEmail $message): void
    {
        $s = $this->settings->getForTenant($message->tenantId);

        $html = $this->twig->render('email/guest_winback.html.twig', [
            'guest_name'       => $message->guestName,
            'action_url'       => $message->bookingUrl,
            'unsubscribe_url'  => $message->unsubscribeUrl,
            'mail_content'     => $s['content']['guest_winback'],
            'design'           => $s['design'],
            'social'           => $s['social'],
            'header_image'     => $s['headerImage'],
        ]);

        $email = (new Email())
            ->from($this->mailerSender)
            ->to($message->guestEmail)
            ->subject('Wir vermissen Sie!')
            ->html($html);

        try {
            $this->mailer->send($email);
            $this->logger->info('Rückgewinnungs-Mail gesendet', [
                'guest_id' => $message->guestId,
                'to'       => $message->guestEmail,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Rückgewinnungs-Mail fehlgeschlagen', [
                'guest_id' => $message->guestId,
                'to'       => $message->guestEmail,
                'error'    => $e->getMessage(),
            ]);
            throw $e;
        }
    }
}
