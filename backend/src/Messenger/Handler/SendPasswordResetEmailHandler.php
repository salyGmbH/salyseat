<?php

declare(strict_types=1);

namespace App\Messenger\Handler;

use App\Messenger\Message\SendPasswordResetEmail;
use App\Module\Auth\Application\Command\RequestPasswordReset\RequestPasswordResetCommand;
use App\Module\Auth\Application\Command\RequestPasswordReset\RequestPasswordResetHandler;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;
use Twig\Environment;

#[AsMessageHandler]
final class SendPasswordResetEmailHandler
{
    public function __construct(
        private readonly RequestPasswordResetHandler $requestReset,
        private readonly MailerInterface             $mailer,
        private readonly Environment                 $twig,
        private readonly LoggerInterface             $logger,
        private readonly string                      $mailerSender,
        private readonly string                      $adminAppUrl,
    ) {}

    public function __invoke(SendPasswordResetEmail $message): void
    {
        $reset = ($this->requestReset)(new RequestPasswordResetCommand($message->email));
        if ($reset === null) {
            return;
        }

        // Token im URL-FRAGMENT (#token=…), nicht in der Query: Fragmente werden
        // weder an den Server noch als Referer an Dritte gesendet und tauchen
        // nicht in Webserver-Logs auf. Ein Klick auf den Link (oder ein
        // Mail-Scanner, der ihn vorab abruft) verbraucht das Token nicht —
        // eingelöst wird nur per POST aus der App.
        $resetUrl = sprintf(
            '%s/reset-password#token=%s',
            rtrim($this->adminAppUrl, '/'),
            $reset->plainToken,
        );

        $validMinutes = max(1, intdiv($reset->expiresAt->getTimestamp() - time(), 60));
        $params = [
            'name'          => $reset->displayName,
            'reset_url'     => $resetUrl,
            'valid_minutes' => $validMinutes,
        ];

        $email = (new Email())
            ->from($this->mailerSender)
            ->to($reset->email)
            ->subject('Passwort zurücksetzen')
            ->html($this->twig->render('email/password_reset.html.twig', $params))
            ->text($this->twig->render('email/password_reset.txt.twig', $params));

        try {
            $this->mailer->send($email);
            $this->logger->info('Passwort-Reset-Mail gesendet');
        } catch (\Throwable $e) {
            // Kein Token/keine Adresse im Log. Retry durch Messenger erzeugt einen
            // neuen Link und ersetzt den alten (RequestPasswordResetHandler).
            $this->logger->error('Passwort-Reset-Mail fehlgeschlagen', ['error' => $e->getMessage()]);
            throw $e;
        }
    }
}
