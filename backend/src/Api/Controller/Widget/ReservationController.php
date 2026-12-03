<?php

declare(strict_types=1);

namespace App\Api\Controller\Widget;

use App\Module\Tenant\Application\TenantEntitlements;
use App\Module\Reservation\Application\Command\CancelReservation\CancelReservationCommand;
use App\Module\Reservation\Application\Command\CancelReservation\CancelReservationHandler;
use App\Module\Reservation\Application\Command\CreateReservation\CreateReservationCommand;
use App\Module\Reservation\Application\Command\CreateReservation\CreateReservationHandler;
use App\Module\Reservation\Application\Dto\ReservationDto;
use App\Module\Reservation\Application\Query\GetReservationByToken\GetReservationByTokenHandler;
use App\Module\Reservation\Application\Query\GetReservationByToken\GetReservationByTokenQuery;
use App\Module\Reservation\Domain\Repository\ReservationRepositoryInterface;
use App\Module\Calendar\Application\IcsFeedGenerator;
use App\Module\Availability\Infrastructure\Persistence\DoctrineOpeningHoursRepository;
use App\Module\Availability\Infrastructure\Persistence\DoctrineSpecialClosingRepository;
use App\Module\Tenant\Application\Menu\PreorderMenuSource;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\Tenant\Infrastructure\Persistence\DoctrineTenantRepository;
use App\Module\Venue\Domain\Entity\Venue;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use App\Module\Tour\Domain\Repository\TourSceneRepositoryInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Route('/reservations')]
class ReservationController extends AbstractController
{
    public function __construct(
        private readonly ValidatorInterface $validator,
        private readonly CreateReservationHandler $createHandler,
        private readonly CancelReservationHandler $cancelHandler,
        private readonly GetReservationByTokenHandler $statusHandler,
        private readonly DoctrineTenantRepository $tenants,
        private readonly EntityManagerInterface $em,
        private readonly DoctrineOpeningHoursRepository $ohRepo,
        private readonly DoctrineSpecialClosingRepository $scRepo,
        private readonly Connection $dbal,
        private readonly ReservationRepositoryInterface $reservationsRepo,
        private readonly IcsFeedGenerator $icsGenerator,
        private readonly TenantEntitlements $entitlements,
        private readonly TourSceneRepositoryInterface $tourScenes,
    ) {}

    /**
     * GET /api/v1/widget/config/{publicKey}
     * Gibt Restaurantname + aktive Venues zurück — kein Auth nötig.
     */
    #[Route('/config/{publicKey}', name: 'widget_config', methods: ['GET'])]
    public function config(string $publicKey): JsonResponse
    {
        $tenant = $this->tenants->findByPublicKey($publicKey);

        if ($tenant === null || !$tenant->isActive()) {
            return $this->json(['error' => 'Restaurant nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $venueList = $this->em->createQueryBuilder()
            ->select('v')
            ->from('App\Module\Venue\Domain\Entity\Venue', 'v')
            ->where('IDENTITY(v.tenant) = :tenantId')
            ->andWhere('v.active = :active')
            ->setParameter('tenantId', $tenant->getId()->toBinary())
            ->setParameter('active', true)
            ->orderBy('v.name', 'ASC')
            ->getQuery()
            ->getResult();

        $closedWeekdays  = [];
        $openingSchedule = [];
        foreach ($this->ohRepo->findByTenant($tenant) as $oh) {
            if (!$oh->isOpen()) {
                $closedWeekdays[] = $oh->getWeekday();
            } else {
                $openingSchedule[$oh->getWeekday()] = [
                    'open_time'  => $oh->getOpenTime(),
                    'close_time' => $oh->getCloseTime(),
                    'breaks'     => $oh->getBreaks() ?? [],
                ];
            }
        }

        // Sonder-Schließtage: nur fullDay=true Einträge als Datumsbereiche ans Widget übergeben.
        // Das Widget prüft beim Kalender-Rendering ob ein Datum in einem Bereich liegt.
        $specialClosedRanges = [];
        foreach ($this->scRepo->findByTenant($tenant) as $sc) {
            if ($sc->isFullDay()) {
                $specialClosedRanges[] = [
                    'date_from' => $sc->getDateFrom()->format('Y-m-d'),
                    'date_to'   => $sc->getDateTo()->format('Y-m-d'),
                ];
            }
        }

        $uiSettings = $tenant->getUiSettings() ?? [];

        // Packages nur ausliefern wenn der Owner "Package-Buchung" im Widget aktiviert hat,
        // und nur aktive Packages — Entwürfe/deaktivierte bleiben intern.
        // Packages sind ein Add-on (im Plan Menü/Maître enthalten): ohne Berechtigung werden
        // sie dem Widget nicht ausgeliefert, auch wenn die Einstellung noch gesetzt ist.
        $packageBuchungAktiv = (bool) ($uiSettings['widgetFunctional']['packageBuchung'] ?? false)
            && $this->entitlements->hasAddon($tenant, 'packages');

        // Bereits verkaufte Menge je Package (kumuliert über alle nicht stornierten
        // Reservierungen, unabhängig vom Datum — das Kontingent gilt für die gesamte
        // Laufzeit des Packages, s. Package::totalQuantity), um "remaining" fürs
        // Widget zu berechnen. Analog zu StatisticsHandler::topPackage().
        $soldByPackageId = [];
        if ($packageBuchungAktiv) {
            $soldRows = $this->dbal->fetchAllAssociative(
                'SELECT rp.package_id AS package_id, COALESCE(SUM(rp.quantity), 0) AS qty
                   FROM reservation_packages rp
                   INNER JOIN reservations r ON r.id = rp.reservation_id
                   INNER JOIN venues       v ON v.id = r.venue_id
                  WHERE v.tenant_id = UNHEX(REPLACE(?, \'-\', \'\'))
                    AND r.status != \'cancelled\'
                  GROUP BY rp.package_id',
                [$tenant->getId()->toRfc4122()],
            );
            $soldByPackageId = array_column($soldRows, 'qty', 'package_id');
        }

        // Essenswünsche (unverbindliche Vorauswahl aus der digitalen Speisekarte):
        // nur wenn im Widget aktiviert UND Add-on "speisekarte" gebucht. Ausgeliefert
        // werden nur die für die Auswahl nötigen Felder — keine Design-/PDF-Daten.
        $preorderMenu = $this->isPreorderEnabled($uiSettings, $tenant)
            ? $this->buildPreorderMenu(PreorderMenuSource::sections($uiSettings))
            : [];

        $packages = $packageBuchungAktiv
            ? array_values(array_map(function (array $p) use ($soldByPackageId) {
                $totalQuantity = isset($p['totalQuantity']) && $p['totalQuantity'] !== null && $p['totalQuantity'] !== ''
                    ? (int) $p['totalQuantity']
                    : null;
                $sold = (int) ($soldByPackageId[$p['id'] ?? null] ?? 0);

                return [
                    'id'             => $p['id']             ?? null,
                    'name'           => $p['name']            ?? '',
                    'description'    => $p['description']     ?? '',
                    'category'       => $p['category']        ?? 'sonstiges',
                    'pricePerPerson' => $p['pricePerPerson']  ?? 0,
                    'minPeople'      => $p['minPeople']       ?? 1,
                    'maxPeople'      => $p['maxPeople']       ?? 99,
                    'durationHours'  => $p['durationHours']   ?? null,
                    'includes'       => $p['includes']        ?? [],
                    'image'          => $p['image']           ?? null,
                    'totalQuantity'  => $totalQuantity,
                    'remaining'      => $totalQuantity !== null ? max(0, $totalQuantity - $sold) : null,
                    'validFrom'      => $p['validFrom'] ?? null,
                    'validTo'        => $p['validTo']   ?? null,
                ];
            }, array_filter($uiSettings['packages'] ?? [], fn (array $p) => !empty($p['active']))))
            : [];

        // Venue-Sperrzeiten (alle zukünftigen + laufenden) für das Widget laden
        $venueBlockRows = $this->dbal->fetchAllAssociative(
            'SELECT LOWER(CONCAT(
                SUBSTR(HEX(venue_id),1,8), \'-\',
                SUBSTR(HEX(venue_id),9,4), \'-\',
                SUBSTR(HEX(venue_id),13,4), \'-\',
                SUBSTR(HEX(venue_id),17,4), \'-\',
                SUBSTR(HEX(venue_id),21)
             )) AS venue_id,
             date_from, date_to, full_day, time_from, time_to
               FROM venue_blocks vb
              WHERE vb.venue_id IN (
                SELECT id FROM venues WHERE tenant_id = UNHEX(REPLACE(?, \'-\', \'\'))
              )
                AND date_to >= ?',
            // "Heute" aus PHP (App-Zeitzone) statt CURDATE(): der MySQL-Server läuft
            // in UTC, zwischen 0 und 2 Uhr Ortszeit wäre CURDATE() noch "gestern".
            [$tenant->getId()->toRfc4122(), (new \DateTimeImmutable('today'))->format('Y-m-d')],
        );

        // Gruppieren nach venue_id
        $venueBlocksByVenue = [];
        foreach ($venueBlockRows as $row) {
            $venueBlocksByVenue[$row['venue_id']][] = [
                'date_from' => $row['date_from'],
                'date_to'   => $row['date_to'],
                'full_day'  => (bool) $row['full_day'],
                'time_from' => $row['time_from'],
                'time_to'   => $row['time_to'],
            ];
        }

        return $this->json([
            'name'         => $tenant->getName(),
            'venues'       => array_map(fn ($v) => [
                'id'           => $v->getId()->toRfc4122(),
                'name'         => $v->getName(),
                'category'     => $v->getCategory(),
                'address'      => $v->getAddress(),
                'tables'       => $v->getLayout()['tables'] ?? [],
                'walls'        => $v->getLayout()['walls']  ?? [],
                'decors'       => $v->getLayout()['decors'] ?? [],
                'blockedRanges' => $venueBlocksByVenue[$v->getId()->toRfc4122()] ?? [],
            ], $venueList),
            'widgetDesign'         => $uiSettings['widgetDesign'] ?? null,
            'widgetFunctional'     => array_merge(
                $uiSettings['widgetFunctional'] ?? [],
                [
                    'defaultDurationMinutes' => $uiSettings['reservationTiming']['defaultDurationMinutes'] ?? 120,
                    // Clean-up-Puffer (Minuten vor/nach einer Reservierung, in denen der
                    // Tisch für andere Buchungen gesperrt bleibt) — muss dem Widget bekannt
                    // sein, damit die Zeitslot-Verfügbarkeitsprüfung (timeSlots() in
                    // start.component.ts) denselben Puffer anwendet wie die tatsächliche
                    // Tischzuweisung beim Absenden (findBestTable() in
                    // CreateReservationHandler.php). Ohne diesen Wert könnte das Widget
                    // einen Slot als buchbar anzeigen, den das Backend beim echten Absenden
                    // wegen des Puffers ablehnt — die Reservierung landet dann unbemerkt auf
                    // der Warteliste, obwohl die Auswahl im Widget frei aussah.
                    'cleanupMinutes' => !empty($uiSettings['reservationTiming']['cleanupEnabled'])
                        ? (int) ($uiSettings['reservationTiming']['cleanupMinutes'] ?? 0)
                        : 0,
                ],
                // Nicht gebuchte Add-ons im Widget ausschalten (nur abschalten, nie einschalten).
                $this->entitlements->hasAddon($tenant, 'speisekarte') ? [] : ['speisekarte' => false, 'essenswuensche' => false],
                // Ohne Gerichte auf der Karte gibt es nichts auszuwählen.
                $preorderMenu === [] ? ['essenswuensche' => false] : [],
                $this->entitlements->hasAddon($tenant, 'packages')    ? [] : ['packageBuchung' => false],
                // Virtueller Rundgang: nur mit Add-on und wenn es überhaupt Standpunkte gibt —
                // sonst zeigt das Widget einen Button, hinter dem nichts ist. Die Szenen
                // selbst lädt das Widget erst beim Öffnen (Widget\TourController).
                !empty($uiSettings['widgetFunctional']['virtualTour'])
                    && $this->entitlements->hasAddon($tenant, 'rundgang')
                    && $this->tourScenes->existsForTenant($tenant) ? [] : ['virtualTour' => false],
            ),
            'widgetLanguage'       => $uiSettings['widgetLanguage'] ?? 'de',
            'allergene'            => $uiSettings['allergene'] ?? [],
            'packages'             => $packages,
            'preorderMenu'         => $preorderMenu,
            'stripePublishableKey' => $uiSettings['stripeSettings']['publishableKey'] ?? null,
            // §7 Abs. 3 UWG verlangt, dass der Gast BEIM SAMMELN der E-Mail-Adresse
            // auf sein Widerspruchsrecht hingewiesen wird — das Widget zeigt daher
            // beim Kontaktformular einen Hinweis, sobald der Tenant die automatische
            // Rückgewinnungs-Mail aktiviert hat (s. GuestUnsubscribeController für
            // den eigentlichen Widerspruchsweg).
            'winbackEnabled'       => (bool) ($uiSettings['guestWinbackSettings']['enabled'] ?? false),
            'closedWeekdays'      => $closedWeekdays,
            'openingSchedule'     => $openingSchedule,
            'specialClosedRanges' => $specialClosedRanges,
        ]);
    }

    /**
     * POST /api/v1/widget/reservations
     * Erstellt eine Reservierung. venue_id bestimmt welches Venue gebucht wird.
     */
    #[Route('', name: 'widget_reservation_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);

        $constraints = new Assert\Collection([
            'venue_id'    => [new Assert\NotBlank(), new Assert\Uuid()],
            'guest_name'  => [new Assert\NotBlank(), new Assert\Length(min: 2, max: 255)],
            'guest_first_name' => new Assert\Optional([new Assert\Length(max: 255)]),
            'guest_email' => [new Assert\NotBlank(), new Assert\Email()],
            'guest_phone' => new Assert\Optional([new Assert\Length(max: 20)]),
            'party_size'  => [new Assert\NotBlank(), new Assert\Range(min: 1, max: 50)],
            'starts_at'   => [new Assert\NotBlank(), new Assert\DateTime(\DateTimeInterface::ATOM)],
            'notes'       => new Assert\Optional([new Assert\Length(max: 1000)]),
            'occasion'    => new Assert\Optional([new Assert\Length(max: 255)]),
            'table_id'         => new Assert\Optional([new Assert\Type('integer'), new Assert\Positive()]),
            'duration_minutes' => new Assert\Optional([new Assert\Type('integer'), new Assert\Positive()]),
            'packages'         => new Assert\Optional([new Assert\Type('array')]),
            'kinder_stuehle'   => new Assert\Optional([new Assert\Type('integer'), new Assert\PositiveOrZero()]),
            'preorder_items'   => new Assert\Optional([new Assert\Type('array'), new Assert\Count(max: 100)]),
        ]);

        $violations = $this->validator->validate($data ?? [], $constraints);

        if (count($violations) > 0) {
            $errors = [];
            foreach ($violations as $violation) {
                $errors[$violation->getPropertyPath()] = $violation->getMessage();
            }
            return $this->json(['errors' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Tenant für die Feature-Prüfung der Essenswünsche (Handler prüft Venue/Tenant
        // ohnehin nochmal — hier nur, ob das Feld überhaupt angenommen wird).
        $tenantForPreorder = $this->em->getRepository(Venue::class)->find($data['venue_id'])?->getTenant();
        $tenantSettings    = $tenantForPreorder?->getUiSettings() ?? [];

        try {
            $reservation = ($this->createHandler)(new CreateReservationCommand(
                venueId:     $data['venue_id'],
                guestName:   $data['guest_name'],
                guestEmail:  $data['guest_email'],
                partySize:   (int) $data['party_size'],
                startsAt:    $this->parseStartsAtInVenueTimezone($data['venue_id'], $data['starts_at']),
                guestPhone:  $data['guest_phone'] ?? null,
                guestNotes:  $data['notes'] ?? null,
                guestFirstName:  ($data['guest_first_name'] ?? '') !== '' ? (string) $data['guest_first_name'] : null,
                occasion:        ($data['occasion'] ?? '') !== '' ? (string) $data['occasion'] : null,
                tableNumber:     isset($data['table_id'])         ? (int) $data['table_id']         : null,
                durationMinutes: isset($data['duration_minutes']) ? (int) $data['duration_minutes'] : null,
                source:          'online',
                packages:        $data['packages'] ?? null,
                kinderStuehle:   isset($data['kinder_stuehle']) ? (int) $data['kinder_stuehle'] : 0,
                // Nur übernehmen, wenn das Feature aktiv ist — sonst still verwerfen
                // (veraltetes Widget im Browser-Cache soll die Buchung nicht scheitern lassen).
                preorderItems:   $this->isPreorderEnabled($tenantSettings, $tenantForPreorder) ? ($data['preorder_items'] ?? null) : null,
            ));
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(
            [
                'reservation' => ReservationDto::fromEntity($reservation)->toPublicArray(),
                'message'     => 'Reservierung erfolgreich erstellt. Sie erhalten eine Bestätigungsmail.',
            ],
            Response::HTTP_CREATED,
        );
    }

    /** Essenswünsche aktiv: Schalter im Widget an UND Add-on "speisekarte" gebucht. */
    private function isPreorderEnabled(array $uiSettings, ?Tenant $tenant): bool
    {
        return $tenant !== null
            && (bool) ($uiSettings['widgetFunctional']['essenswuensche'] ?? false)
            && $this->entitlements->hasAddon($tenant, 'speisekarte');
    }

    /**
     * Speisekarte für die Essenswünsche im Widget — nur Rubriken mit Gerichten,
     * nur die für die Auswahl nötigen Felder.
     *
     * @return list<array{id: string, title: string, dishes: list<array>}>
     */
    private function buildPreorderMenu(mixed $sections): array
    {
        $result = [];
        foreach (is_array($sections) ? $sections : [] as $section) {
            if (!is_array($section)) continue;
            $dishes = [];
            foreach ($section['gerichte'] ?? [] as $g) {
                if (!is_array($g) || ($g['id'] ?? '') === '' || trim((string) ($g['name'] ?? '')) === '') continue;
                $dishes[] = [
                    'id'          => (string) $g['id'],
                    'name'        => (string) $g['name'],
                    'description' => (string) ($g['description'] ?? ''),
                    'price'       => (string) ($g['price'] ?? ''),
                    'allergene'   => array_values(array_filter((array) ($g['allergene'] ?? []), 'is_string')),
                ];
            }
            if ($dishes !== []) {
                $result[] = [
                    'id'     => (string) ($section['id'] ?? ''),
                    'title'  => (string) ($section['title'] ?? ''),
                    'dishes' => $dishes,
                ];
            }
        }

        return $result;
    }

    /**
     * Baut $startsAt aus dem vom Widget gesendeten ATOM-String, ABER mit der
     * echten Zeitzone des Venues statt des vom String mitgelieferten Offsets.
     *
     * Grund: reservations.service.ts (toAtomDateTime()) hängt an die vom Gast
     * gewählte Uhrzeit den Zeitzonen-Offset des GASTE-GERÄTS an, nicht den
     * des Venues — die Uhrzeit selbst ("19:00") ist zwar korrekt, der Offset
     * kann aber falsch sein, wenn das Gerät des Gasts in einer anderen
     * Zeitzone steht als das Restaurant. Im Backend selbst fällt das i. d. R.
     * nicht auf, da überall nur die Uhrzeit-Komponenten (format('H:i') etc.)
     * gelesen werden, nie eine echte Offset-Umrechnung stattfindet — außer in
     * MewsConnector::createReservation(), das ->setTimezone(UTC) aufruft und
     * damit den (ggf. falschen) Offset tatsächlich verrechnet. Ein Gast, der
     * z. B. aus den USA einen Tisch für 19:00 in einem Berliner Restaurant
     * bucht, würde sonst mit falscher Uhrzeit ins angebundene PMS gepusht.
     *
     * Wir verwerfen daher den mitgelieferten Offset komplett und übernehmen
     * nur Datum+Uhrzeit (erste 19 Zeichen, "Y-m-dTH:i:s"), getaggt mit der
     * tatsächlichen Venue-Zeitzone.
     */
    private function parseStartsAtInVenueTimezone(string $venueId, string $rawStartsAt): \DateTimeImmutable
    {
        $venue    = $this->em->getRepository(Venue::class)->find($venueId);
        $timezone = new \DateTimeZone($venue?->getTimezone() ?? 'Europe/Berlin');

        // Nur die naiven Datum/Uhrzeit-Komponenten übernehmen — der im String
        // enthaltene Offset (letzte 6 Zeichen bei ATOM-Format) wird bewusst
        // ignoriert, s. Docblock oben.
        $naive = substr($rawStartsAt, 0, 19);

        return new \DateTimeImmutable($naive, $timezone);
    }

    /**
     * GET /api/v1/widget/reservations/by-payment-intent/{paymentIntentId}
     *
     * Rekonstruiert den Erfolgs-Bildschirm (Name, Datum, Kalender-Export …)
     * nach einer 3-D-Secure-/SEPA-Zahlungsbestätigung. Stripe leitet dafür
     * per vollständigem Seiten-Reload auf `return_url` zurück (siehe
     * confirmPayment() im Widget) — die Angular-Komponente wird dabei neu
     * instanziiert, jeglicher In-Memory-State (Reservation-Token, Gastname
     * etc.) geht verloren. Der `payment_intent`-Query-Parameter, den Stripe
     * selbst an die Redirect-URL anhängt, ist der einzige noch vorhandene
     * Bezug zur Reservierung — daher die Suche darüber statt über das
     * (nicht mehr vorhandene) Gast-Token.
     */
    #[Route('/by-payment-intent/{paymentIntentId}', name: 'widget_reservation_by_payment_intent', methods: ['GET'])]
    public function byPaymentIntent(string $paymentIntentId): JsonResponse
    {
        $reservation = $this->reservationsRepo->findByPaymentIntentId($paymentIntentId);

        if ($reservation === null) {
            return $this->json(['error' => 'Reservierung nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        return $this->json(ReservationDto::fromEntity($reservation)->toPublicArray());
    }

    /**
     * GET /api/v1/widget/reservations/{token}/calendar.ics
     *
     * Einzel-Event-.ics-Download für genau diese Reservierung — Ziel des
     * "Apple Kalender"-Links in Widget-Erfolgs-Screen und Bestätigungsmail.
     * Apple Mail/iOS haben kein Web-Deeplink-Schema wie Google/Outlook;
     * ein Klick auf einen normalen https-Link mit `text/calendar`-Response
     * öffnet dort aber ebenfalls direkt den "Hinzufügen"-Dialog. Nutzt
     * denselben IcsFeedGenerator wie der Personal-Abo-Feed, nur mit genau
     * einer Reservierung statt allen des Tenants.
     */
    #[Route('/{token}/calendar.ics', name: 'widget_reservation_calendar_ics', methods: ['GET'])]
    public function calendarIcs(string $token): Response
    {
        $reservation = $this->reservationsRepo->findByToken($token);
        if ($reservation === null) {
            return new Response('Not found', Response::HTTP_NOT_FOUND);
        }

        $ics = $this->icsGenerator->generate($reservation->getVenue()->getTenant(), [$reservation]);

        $response = new Response($ics);
        $response->headers->set('Content-Type', 'text/calendar; charset=utf-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="reservierung.ics"');

        return $response;
    }

    /**
     * GET /api/v1/widget/reservations/{token}
     * Gibt den Status einer Reservierung zurück (für Gast-Links).
     */
    #[Route('/{token}', name: 'widget_reservation_status', methods: ['GET'])]
    public function status(string $token): JsonResponse
    {
        try {
            $dto = ($this->statusHandler)(new GetReservationByTokenQuery($token));
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        }

        return $this->json($dto->toPublicArray());
    }

    /**
     * DELETE /api/v1/widget/reservations/{token}
     * Storniert eine Reservierung durch den Gast.
     */
    #[Route('/{token}', name: 'widget_reservation_cancel', methods: ['DELETE'])]
    public function cancel(string $token): JsonResponse
    {
        try {
            ($this->cancelHandler)(new CancelReservationCommand($token));
        } catch (\DomainException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['message' => 'Reservierung wurde erfolgreich storniert.']);
    }
}
