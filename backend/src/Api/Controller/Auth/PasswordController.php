<?php

declare(strict_types=1);

namespace App\Api\Controller\Auth;

use App\Api\Security\PublicRateLimitSubscriber;
use App\Messenger\Message\SendPasswordResetEmail;
use App\Module\Auth\Application\Command\ChangePassword\ChangePasswordCommand;
use App\Module\Auth\Application\Command\ChangePassword\ChangePasswordHandler;
use App\Module\Auth\Application\Command\Login\LoginHandler;
use App\Module\Auth\Application\Command\ResetPassword\ResetPasswordCommand;
use App\Module\Auth\Application\Command\ResetPassword\ResetPasswordHandler;
use App\Module\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * POST /api/v1/auth/forgot-password  — öffentlich: Reset-Link per Mail anfordern
 * POST /api/v1/auth/reset-password   — öffentlich: mit Token neues Passwort setzen
 * POST /api/v1/auth/change-password  — JWT: eigenes Passwort ändern
 *
 * Die ersten beiden stehen in security.yaml als PUBLIC_ACCESS.
 */
class PasswordController extends AbstractController
{
    public function __construct(
        private readonly ValidatorInterface    $validator,
        private readonly MessageBusInterface   $bus,
        private readonly RateLimiterFactory    $passwordResetIpLimiter,
        private readonly RateLimiterFactory    $passwordResetEmailLimiter,
        private readonly RateLimiterFactory    $passwordResetConfirmIpLimiter,
        private readonly RateLimiterFactory    $passwordChangeUserLimiter,
        private readonly ResetPasswordHandler  $resetHandler,
        private readonly ChangePasswordHandler $changeHandler,
    ) {}

    #[Route('/forgot-password', name: 'auth_forgot_password', methods: ['POST'])]
    public function forgot(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $data = is_array($data) ? $data : [];

        $violations = $this->validator->validate($data, new Assert\Collection([
            'email' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Email(), new Assert\Length(max: 180)],
        ]));
        if (count($violations) > 0) {
            return $this->json(['error' => 'Bitte gib eine gültige E-Mail-Adresse ein.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $email = trim($data['email']);

        // Pro IP: bremst Massen-Anfragen (Mail-Bombing fremder Postfächer, Enumeration).
        $ipLimit = $this->passwordResetIpLimiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$ipLimit->isAccepted()) {
            return PublicRateLimitSubscriber::tooManyRequests($ipLimit->getRetryAfter());
        }

        // Pro Ziel-Adresse: schützt das Postfach des Opfers. Bei Überschreitung
        // KEIN 429 — die Antwort bleibt identisch, sonst wäre am Limit erkennbar,
        // dass die Adresse schon mehrfach angefragt wurde. Der Nachteil (jemand
        // kann das Kontingent einer fremden Adresse aufbrauchen) ist durch das
        // IP-Limit oben begrenzt.
        $emailLimit = $this->passwordResetEmailLimiter->create(mb_strtolower($email))->consume();
        if ($emailLimit->isAccepted()) {
            // Lookup, Token und Mailversand laufen im Worker → Antwortzeit ist
            // für bekannte und unbekannte Adressen identisch.
            $this->bus->dispatch(new SendPasswordResetEmail($email));
        }

        return $this->json(
            ['message' => 'Falls ein Konto mit dieser E-Mail-Adresse existiert, haben wir dir einen Link zum Zurücksetzen des Passworts gesendet.'],
            Response::HTTP_ACCEPTED,
        );
    }

    #[Route('/reset-password', name: 'auth_reset_password', methods: ['POST'])]
    public function reset(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $data = is_array($data) ? $data : [];

        $violations = $this->validator->validate($data, new Assert\Collection([
            'token'    => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Length(max: 200)],
            'password' => [new Assert\NotBlank(), new Assert\Type('string')],
        ]));
        if (count($violations) > 0) {
            return $this->json(['error' => 'Ungültige Eingabe.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $limit = $this->passwordResetConfirmIpLimiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$limit->isAccepted()) {
            return PublicRateLimitSubscriber::tooManyRequests($limit->getRetryAfter());
        }

        try {
            ($this->resetHandler)(new ResetPasswordCommand($data['token'], $data['password']));
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['message' => 'Dein Passwort wurde geändert. Du kannst dich jetzt anmelden.']);
    }

    #[Route('/change-password', name: 'auth_change_password', methods: ['POST'])]
    public function change(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        $data = is_array($data) ? $data : [];

        $violations = $this->validator->validate($data, new Assert\Collection([
            'currentPassword' => [new Assert\NotBlank(), new Assert\Type('string')],
            'newPassword'     => [new Assert\NotBlank(), new Assert\Type('string')],
        ]));
        if (count($violations) > 0) {
            return $this->json(['error' => 'Bitte fülle alle Felder aus.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Ein gestohlenes JWT darf nicht genutzt werden, um das aktuelle Passwort
        // durchzuprobieren (und es dann zu ändern).
        $limit = $this->passwordChangeUserLimiter->create($user->getId()->toRfc4122())->consume();
        if (!$limit->isAccepted()) {
            return PublicRateLimitSubscriber::tooManyRequests($limit->getRetryAfter());
        }

        try {
            $token = ($this->changeHandler)(new ChangePasswordCommand($user, $data['currentPassword'], $data['newPassword']));
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json([
            'message'   => 'Dein Passwort wurde geändert.',
            'token'     => $token,
            'expiresIn' => LoginHandler::JWT_TTL,
        ]);
    }
}
