<?php

declare(strict_types=1);

namespace App\Messenger\Handler;

use App\Messenger\Message\SendShiftPlanPublished;
use App\Messenger\Service\TenantEmailSettingsProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;
use Twig\Environment;

#[AsMessageHandler]
final class SendShiftPlanPublishedHandler
{
    public function __construct(
        private readonly MailerInterface              $mailer,
        private readonly Environment                  $twig,
        private readonly TenantEmailSettingsProvider  $settings,
        private readonly LoggerInterface              $logger,
        private readonly string                       $mailerSender,
    ) {}

    public function __invoke(SendShiftPlanPublished $message): void
    {
        $s = $this->settings->getForTenant($message->tenantId);

        $html = $this->twig->render('email/shift_plan_published.html.twig', [
            'guest_name'   => $message->recipientName,
            'venue_name'   => $message->venueName,
            'week_label'   => $message->weekLabel,
            'lines'        => $message->lines,
            'is_update'    => $message->isUpdate,
            'design'       => $s['design'],
            'social'       => $s['social'],
            'header_image' => $s['headerImage'],
        ]);

        $email = (new Email())
            ->from($this->mailerSender)
            ->to($message->recipientEmail)
            ->subject(sprintf(
                $message->isUpdate ? 'Dein Schichtplan wurde geändert – %s' : 'Dein Schichtplan – %s',
                $message->weekLabel,
            ))
            ->html($html);

        try {
            $this->mailer->send($email);
            $this->logger->info('Schichtplan-Veröffentlichungs-Mail gesendet', [
                'to'     => $message->recipientEmail,
                'tenant' => $message->tenantId,
                'update' => $message->isUpdate,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Schichtplan-Veröffentlichungs-Mail fehlgeschlagen', [
                'to'    => $message->recipientEmail,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }
}
