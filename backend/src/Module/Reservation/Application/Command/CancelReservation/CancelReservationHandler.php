<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Command\CancelReservation;

use App\Messenger\Message\SendCancellationEmail;
use App\Module\Payment\Application\ReservationPaymentReleaser;
use App\Module\Reservation\Domain\Entity\Reservation;
use App\Module\Reservation\Domain\Entity\ReservationStatus;
use App\Module\Reservation\Domain\Repository\ReservationRepositoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final class CancelReservationHandler
{
    public function __construct(
        private readonly ReservationRepositoryInterface $reservations,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
        private readonly ReservationPaymentReleaser $paymentReleaser,
    ) {}

    public function __invoke(CancelReservationCommand $cmd): Reservation
    {
        $reservation = $this->reservations->findByToken($cmd->token)
            ?? throw new \DomainException('Reservierung nicht gefunden.');

        if ($reservation->isCancelled()) {
            throw new \DomainException('Die Reservierung wurde bereits storniert.');
        }

        // Ein Gast darf nur eine noch offene Reservierung stornieren. Vorher konnte
        // der (per Mail weitergegebene) Storno-Link auch eine bereits besuchte,
        // beendete oder als No-Show geführte Reservierung nachträglich auf
        // "storniert" setzen und so die Historie und die Statistik verfälschen.
        if (!in_array($reservation->getStatus(), [ReservationStatus::PENDING, ReservationStatus::CONFIRMED], true)) {
            throw new \DomainException('Diese Reservierung kann nicht mehr online storniert werden.');
        }

        $this->assertWithinCancellationDeadline($reservation);

        $reservation->cancel();

        // Offene Kartenreservierung / unbezahlten Intent bei Stripe freigeben.
        $this->paymentReleaser->releaseIfHeld($reservation);

        $this->logger->info('Reservierung storniert (Gast)', [
            'reservation_id' => $reservation->getId()->toRfc4122(),
            'email'          => $reservation->getGuestEmail(),
            'venue'          => $reservation->getVenue()->getName(),
        ]);

        $this->reservations->save($reservation);

        $this->bus->dispatch(new SendCancellationEmail(
            reservationId: $reservation->getId()->toRfc4122(),
            guestEmail:    $reservation->getGuestEmail(),
            guestName:     $reservation->getGuestName(),
            startsAt:      $reservation->getStartsAt()->format('d.m.Y H:i'),
            venueName:     $reservation->getVenue()->getName(),
            tenantId:      $reservation->getVenue()->getTenant()->getId()->toRfc4122(),
            guestFirstName: $reservation->getGuestFirstName(),
            occasion:       $reservation->getOccasion(),
        ));

        return $reservation;
    }

    /**
     * Ist im Tenant "Online-Stornierung" mit Frist aktiviert, gilt sie auch serverseitig —
     * die Bestätigungsmail verspricht "Stornierung möglich bis X vor der Reservierung",
     * durchgesetzt wurde das bisher nirgends. Ist die Option aus, bleibt das bisherige
     * Verhalten (Storno über den Mail-Link immer möglich) unverändert.
     */
    private function assertWithinCancellationDeadline(Reservation $reservation): void
    {
        $fn = $reservation->getVenue()->getTenant()->getUiSettings()['widgetFunctional'] ?? [];
        if (empty($fn['onlineStornierung'])) {
            return;
        }

        $minutes  = max(0, (int) ($fn['onlineStornierungMinuten'] ?? 120));
        $startsAt = $reservation->getStartsAt();
        $now      = new \DateTimeImmutable('now', $startsAt->getTimezone());

        if ($now > $startsAt->modify(sprintf('-%d minutes', $minutes))) {
            throw new \DomainException(sprintf(
                'Eine Stornierung ist nur bis %s vor der Reservierung möglich. Bitte melde dich telefonisch beim Restaurant.',
                self::formatMinutes($minutes),
            ));
        }
    }

    private static function formatMinutes(int $minutes): string
    {
        if ($minutes < 60) {
            return $minutes . ' Minuten';
        }

        $hours = intdiv($minutes, 60);
        $rest  = $minutes % 60;

        return $rest === 0
            ? ($hours === 1 ? '1 Stunde' : $hours . ' Stunden')
            : sprintf('%d Std. %d Min.', $hours, $rest);
    }
}
