<?php

declare(strict_types=1);

namespace App\Module\Calendar\Application;

use App\Module\Reservation\Domain\Entity\Reservation;

/**
 * Google-/Outlook-Web-Links für "Zum Kalender hinzufügen" in der
 * Bestätigungsmail (siehe SendConfirmationEmailHandler). Bewusst getrennt
 * von IcsFeedGenerator: dessen Beschreibungstext ist für das Personal
 * gedacht (Tischnummer, Gast-Telefon, interne Notizen) — hier braucht der
 * GAST selbst einen einfacheren, kürzeren Text ohne seine eigenen Kontakt-
 * daten. Das clientseitige Pendant im Widget (calendar-export.ts) generiert
 * dieselben zwei Links direkt aus der Create-Reservation-Response — hier,
 * serverseitig mit vollem Entity-Zugriff, kommt zusätzlich die Venue-Adresse
 * als LOCATION mit rein.
 */
final class GuestCalendarLinkBuilder
{
    public function googleUrl(Reservation $r): string
    {
        $tzid = $r->getVenue()->getTimezone();
        $params = [
            'action'   => 'TEMPLATE',
            'text'     => $this->title($r),
            'dates'    => $this->utcStamp($r->getStartsAt(), $tzid) . '/' . $this->utcStamp($r->getEndsAt(), $tzid),
            'details'  => $this->description($r),
            'location' => $this->location($r),
        ];

        return 'https://calendar.google.com/calendar/render?' . http_build_query($params);
    }

    public function outlookUrl(Reservation $r): string
    {
        $tzid = $r->getVenue()->getTimezone();
        $params = [
            'path'     => '/calendar/action/compose',
            'rru'      => 'addevent',
            'startdt'  => $this->isoUtc($r->getStartsAt(), $tzid),
            'enddt'    => $this->isoUtc($r->getEndsAt(), $tzid),
            'subject'  => $this->title($r),
            'body'     => $this->description($r),
            'location' => $this->location($r),
        ];

        return 'https://outlook.live.com/calendar/0/deeplink/compose?' . http_build_query($params);
    }

    private function title(Reservation $r): string
    {
        return 'Reservierung bei ' . $r->getVenue()->getName();
    }

    private function description(Reservation $r): string
    {
        $parts = [$r->getPartySize() . ' Personen'];
        if ($r->getOccasion() !== null && $r->getOccasion() !== '') {
            $parts[] = 'Anlass: ' . $r->getOccasion();
        }
        return implode("\n", $parts);
    }

    private function location(Reservation $r): string
    {
        return $r->getVenue()->getAddress() ?: $r->getVenue()->getName();
    }

    /**
     * Reservation::startsAt/endsAt sind als reines `datetime_immutable`
     * (nicht `datetimetz_immutable`) gemappt — Doctrine hydriert dabei mit
     * der PHP-Default-Timezone des Prozesses (im messenger_worker-Container
     * i. d. R. UTC), NICHT mit der ursprünglichen Venue-Zeitzone. Die reinen
     * Wanduhr-Ziffern (z.B. "20:00") bleiben zwar korrekt erhalten, aber ein
     * direktes ->setTimezone(UTC) auf dem hydrierten Objekt wäre ein No-Op
     * und würde "20:00 Venue-Zeit" fälschlich als "20:00 UTC" ausgeben —
     * bei Europe/Berlin im Sommer zwei Stunden daneben. Genau dieses Problem
     * umgeht IcsFeedGenerator, indem es nur die nackten Ziffern ausliest und
     * die TZID separat als String anhängt; hier bauen wir stattdessen einmal
     * ein frisches, korrekt getaggtes DateTimeImmutable aus denselben
     * Wanduhr-Ziffern + der echten Venue-Zeitzone, bevor wir nach UTC
     * konvertieren (Google/Outlook-Links brauchen echte UTC-Zeitstempel).
     */
    private function inVenueTimezone(\DateTimeImmutable $dt, string $tzid): \DateTimeImmutable
    {
        return new \DateTimeImmutable($dt->format('Y-m-d H:i:s'), new \DateTimeZone($tzid));
    }

    private function utcStamp(\DateTimeImmutable $dt, string $tzid): string
    {
        return $this->inVenueTimezone($dt, $tzid)->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
    }

    private function isoUtc(\DateTimeImmutable $dt, string $tzid): string
    {
        return $this->inVenueTimezone($dt, $tzid)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}