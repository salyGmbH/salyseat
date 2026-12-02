<?php

declare(strict_types=1);

namespace App\Module\Reservation\Domain\Service;

/**
 * Serverseitige Buchungsregeln für Gast-Buchungen (Widget, WhatsApp-Bot).
 *
 * Das Widget filtert unzulässige Slots nur im Browser (buildSlots() in
 * start.component.ts). Wer die API direkt aufruft, konnte deshalb außerhalb
 * der Öffnungszeiten, in der Vergangenheit, an Schließtagen oder mit einer
 * beliebig langen Dauer buchen — und damit Tische über Wochen blockieren.
 * Diese Klasse spiegelt die Widget-Regeln, damit sie auch serverseitig gelten.
 *
 * Bewusst ohne Infrastruktur-Abhängigkeiten (reine Funktion über Eingabedaten),
 * damit sie ohne Datenbank testbar ist.
 */
final class BookingWindowValidator
{
    public const MIN_DURATION_MINUTES       = 15;
    public const MAX_GUEST_DURATION_MINUTES = 480;   // 8 h
    public const MAX_ADMIN_DURATION_MINUTES = 1440;  // 24 h — Sanity-Grenze, keine Geschäftsregel

    /** Wie im Widget (DEFAULT_FROM / DEFAULT_TO), wenn keine Öffnungszeiten gepflegt sind. */
    private const DEFAULT_OPEN  = '10:00';
    private const DEFAULT_CLOSE = '23:00';

    /**
     * Toleranz für die Zeit, die ein Gast im Formular verbringt: Ein beim
     * Öffnen noch gültiger Slot darf beim Absenden nicht sofort abgelehnt
     * werden.
     */
    private const GRACE_MINUTES = 10;

    /**
     * Dauer-Grenzen — gilt für JEDEN Aufrufer (auch Admin), da die Dauer sonst
     * unbegrenzt in die Belegungsberechnung einfließt.
     *
     * @throws \DomainException
     */
    public function assertDurationSane(?int $durationMinutes, bool $adminOverride): void
    {
        if ($durationMinutes === null) {
            return;
        }

        $max = $adminOverride ? self::MAX_ADMIN_DURATION_MINUTES : self::MAX_GUEST_DURATION_MINUTES;
        if ($durationMinutes < self::MIN_DURATION_MINUTES || $durationMinutes > $max) {
            throw new \DomainException('Die gewählte Reservierungsdauer ist ungültig.');
        }
    }

    /**
     * @param array{open?: bool, open_time?: ?string, close_time?: ?string, breaks?: array<int, array{from: string, to: string}>, reason?: ?string} $day
     *        Ergebnis von AvailabilityService::getAvailability() für den Buchungstag.
     * @param array<string, mixed> $functional tenant.uiSettings['widgetFunctional']
     *
     * @throws \DomainException mit endkundentauglicher Meldung
     */
    public function assertGuestBookable(
        \DateTimeImmutable $startsAt,
        array $day,
        array $functional,
        \DateTimeImmutable $now,
    ): void {
        if ($startsAt < $now->modify('-' . self::GRACE_MINUTES . ' minutes')) {
            throw new \DomainException('Der gewählte Zeitpunkt liegt in der Vergangenheit.');
        }

        // Mindestvorlauf — wie im Widget nur am heutigen Tag relevant.
        $lead = max(0, (int) ($functional['mindestvorlaufMinuten'] ?? 60));
        if ($startsAt->format('Y-m-d') === $now->format('Y-m-d')
            && $startsAt < $now->modify(sprintf('+%d minutes', $lead - self::GRACE_MINUTES))
        ) {
            throw new \DomainException('Für diesen Zeitpunkt ist keine Online-Reservierung mehr möglich. Bitte wähle eine spätere Uhrzeit.');
        }

        $this->assertWithinAdvanceLimit($startsAt, $functional, $now);

        if (($day['open'] ?? true) === false) {
            throw new \DomainException('An diesem Tag ist leider geschlossen.');
        }

        $time  = $startsAt->format('H:i');
        $open  = $day['open_time']  ?? self::DEFAULT_OPEN;
        $close = $day['close_time'] ?? self::DEFAULT_CLOSE;

        // Wie buildSlots() im Widget: open <= Startzeit < close.
        if ($time < $open || $time >= $close) {
            throw new \DomainException('Zu dieser Uhrzeit ist leider keine Reservierung möglich.');
        }

        foreach ($day['breaks'] ?? [] as $break) {
            if ($time >= $break['from'] && $time < $break['to']) {
                throw new \DomainException('Zu dieser Uhrzeit ist leider keine Reservierung möglich.');
            }
        }
    }

    private function assertWithinAdvanceLimit(\DateTimeImmutable $startsAt, array $functional, \DateTimeImmutable $now): void
    {
        $value = (int) ($functional['vorausbuchungWert'] ?? 12);
        if ($value <= 0) {
            return;
        }

        $unit  = ($functional['vorausbuchungEinheit'] ?? 'monate') === 'tage' ? 'days' : 'months';
        $today = $now->setTime(0, 0);
        $last  = $today->modify(sprintf('+%d %s', $value, $unit));

        // Wie im Widget: das Datum selbst darf das Limit erreichen (inklusive).
        if ($startsAt->setTime(0, 0) > $last) {
            throw new \DomainException('Reservierungen sind nur bis zum ' . $last->format('d.m.Y') . ' möglich.');
        }
    }
}
