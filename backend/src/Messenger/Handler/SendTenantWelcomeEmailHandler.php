<?php

declare(strict_types=1);

namespace App\Messenger\Handler;

use App\Messenger\Message\SendTenantWelcomeEmail;
use App\Module\Tenant\Infrastructure\Persistence\DoctrineTenantRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

/** Willkommens-Mail an den Admin eines neu angelegten Tenants (ohne Passwort). */
#[AsMessageHandler]
final class SendTenantWelcomeEmailHandler
{
    public function __construct(
        private readonly DoctrineTenantRepository $tenants,
        private readonly MailerInterface          $mailer,
        private readonly Environment              $twig,
        private readonly LoggerInterface          $logger,
        private readonly string                   $mailerSender,
        private readonly string                   $adminAppUrl,
    ) {}

    public function __invoke(SendTenantWelcomeEmail $message): void
    {
        $tenant = $this->tenants->findById(Uuid::fromString($message->tenantId));
        if ($tenant === null) {
            // Tenant wurde inzwischen wieder gelöscht → nichts zu tun.
            $this->logger->warning('Willkommens-Mail: Tenant nicht gefunden', ['tenantId' => $message->tenantId]);
            return;
        }

        $base   = rtrim($this->adminAppUrl, '/');
        $params = [
            'restaurant'   => $tenant->getName(),
            'login_email'  => $message->email,
            'staff_number' => $message->adminStaffNumber,
            'login_url'    => $base . '/login',
            'forgot_url'   => $base . '/forgot-password',
        ];

        $email = (new Email())
            ->from($this->mailerSender)
            ->to($message->email)
            ->subject(sprintf('Willkommen bei SALY – %s', $tenant->getName()))
            ->html($this->twig->render('email/tenant_welcome.html.twig', $params))
            ->text($this->twig->render('email/tenant_welcome.txt.twig', $params));

        try {
            $this->mailer->send($email);
            $this->logger->info('Willkommens-Mail gesendet', ['tenantId' => $message->tenantId]);
        } catch (\Throwable $e) {
            $this->logger->error('Willkommens-Mail fehlgeschlagen', [
                'tenantId' => $message->tenantId,
                'error'    => $e->getMessage(),
            ]);
            throw $e;
        }
    }
}
