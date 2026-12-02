<?php

declare(strict_types=1);

namespace App\Api\Controller\Admin;

use App\Api\Security\Attribute\RequiresPlanFeature;
use App\Module\Notiz\Domain\Entity\Notiz;
use App\Module\Notiz\Infrastructure\Persistence\DoctrineNotizenRepository;
use App\Module\Staff\Infrastructure\Persistence\DoctrineStaffRepository;
use App\Module\Tenant\Domain\Entity\Tenant;
use App\Module\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

#[Route('/notizen')]
// Abo-Grenze serverseitig: Notizen (ab Plan Menü). Ohne Berechtigung 403 (EntitlementSubscriber).
#[RequiresPlanFeature('notizen')]
class NotizenController extends AbstractController
{
    private const COLORS     = ['default', 'info', 'success', 'warn'];
    private const TITLE_MAX  = 255;   // = Spaltenlänge in `notizen`

    public function __construct(
        private readonly DoctrineNotizenRepository $repo,
        private readonly DoctrineStaffRepository   $staffRepo,
    ) {}

    /**
     * Optionale Query-Parameter `from` und `to` ("YYYY-MM-DD", beide
     * inklusive) grenzen den Zeitraum ein. Ohne sie kommt weiterhin der ganze
     * Bestand — die Notizenseite braucht ihn für die Markierungen im Kalender.
     * Das Float-Panel holt damit nur noch den laufenden Tag, statt nach jeder
     * Änderung die gesamte Historie des Tenants durchs Netz zu ziehen.
     */
    #[Route('', name: 'admin_notizen_list', methods: ['GET'])]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        // Ungültige Werte werden abgelehnt, nicht verworfen. Vorher fielen sie
        // still auf null zurück — und null heißt "keine Einschränkung", der
        // Fallback war also der komplette Bestand statt des gemeinten
        // Ausschnitts. Ein Tippfehler im Parameter lieferte damit schweigend
        // mehr Daten als verlangt.
        $from = $this->dateParam($request, 'from');
        $to   = $this->dateParam($request, 'to');

        if ($from === false || $to === false) {
            return $this->json(
                ['error' => 'from und to müssen im Format YYYY-MM-DD vorliegen.'],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        // Vertauschte Grenzen ergaben eine leere Liste ohne jeden Hinweis —
        // von "es gibt nichts" nicht zu unterscheiden.
        if ($from !== null && $to !== null && $from > $to) {
            return $this->json(
                ['error' => 'from darf nicht nach to liegen.'],
                Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        // Nur hier wird die volle Staff-Map gebraucht: bei einer Liste wären
        // Einzelabfragen pro Notiz teurer als das einmalige Laden.
        $staffByEmail = [];
        foreach ($this->staffRepo->findByTenant($tenant) as $staff) {
            if ($staff->getEmail() !== null) {
                $staffByEmail[strtolower($staff->getEmail())] = $staff;
            }
        }

        return $this->json(array_map(
            fn(Notiz $n) => $this->serialize($n, $staffByEmail),
            $this->repo->findByTenant($tenant, $from, $to),
        ));
    }

    /**
     * Die Tage mit Notizen, als reine Datums-Strings. Der Kalender auf der
     * Notizenseite markiert damit seine Punkte, ohne dass die Seite dafür jede
     * Notiz des Tenants laden muss.
     *
     * Zwei Listen statt einer: `all` sind alle Tage mit Notizen (die Punkte),
     * `open` nur die mit mindestens einer unerledigten. Aus `open` färbt der
     * Kalender vergangene Tage rot — ob ein Tag vergangen ist, entscheidet das
     * Frontend, weil nur dort die Zeitzone des Nutzers bekannt ist. Ein Server
     * in UTC hätte für europäische Nutzer bis zu zwei Stunden täglich den
     * falschen "heute".
     *
     * Kein Konflikt mit `/{id}`: die beiden dortigen Routen sind auf PATCH und
     * DELETE beschränkt und verlangen zusätzlich eine UUID.
     */
    #[Route('/dates', name: 'admin_notizen_dates', methods: ['GET'])]
    public function dates(#[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        return $this->json([
            'all'  => $this->repo->findDatesByTenant($tenant),
            'open' => $this->repo->findDatesByTenant($tenant, true),
        ]);
    }

    /**
     * Liest einen Query-Parameter als "YYYY-MM-DD".
     *
     * Drei Ausgänge, die der Aufrufer unterscheiden können muss: der Wert,
     * `null` für "nicht mitgeschickt" (= keine Einschränkung) und `false` für
     * "mitgeschickt, aber kaputt". Vorher ergaben die letzten beiden Fälle
     * beide `null`, und ein fehlerhafter Filter sah damit aus wie gar keiner.
     */
    private function dateParam(Request $request, string $key): string|false|null
    {
        $value = $request->query->get($key);
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value)) {
            return false;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return ($parsed !== false && $parsed->format('Y-m-d') === $value) ? $value : false;
    }

    #[Route('', name: 'admin_notizen_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        $data = $this->decodeBody($request);

        $date  = $this->str($data, 'date');
        $title = $this->str($data, 'title');
        $time  = $this->str($data, 'time');
        $text  = $this->str($data, 'text');
        $color = $this->str($data, 'color');

        $error = $this->validate($date, $time, $title);
        if ($error !== null) {
            return $this->json(['error' => $error], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Eine leere Farbe heißt "nicht mitgeschickt" und ergibt 'default'; ein
        // gesetzter, aber unbekannter Wert ist dagegen ein Fehler. Vorher fiel
        // create() hier still auf 'default' zurück, während update() bei
        // demselben Wert mit 422 antwortete — derselbe Eingabefehler, zwei
        // Reaktionen, je nachdem ob die Notiz schon existierte.
        if ($color !== '' && !in_array($color, self::COLORS, true)) {
            return $this->json(['error' => 'color ist ungültig.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $notiz = new Notiz($tenant, $date, $title);
        $notiz->setTime($time === '' ? null : $time);
        $notiz->setText($text === '' ? null : $text);
        $notiz->setColor($color === '' ? 'default' : $color);
        $notiz->setCreatedBy($user);

        $this->repo->save($notiz);

        return $this->json($this->serializeOne($notiz, $tenant), Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'admin_notizen_update', methods: ['PATCH'], requirements: ['id' => Requirement::UUID])]
    public function update(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        $notiz = $this->repo->findByIdAndTenant(Uuid::fromString($id), $tenant);
        if ($notiz === null) {
            return $this->json(['error' => 'Notiz nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $data = $this->decodeBody($request);

        // Nur die mitgeschickten Felder anfassen (PATCH), aber jedes davon
        // validieren. Vorher ließ `isset($data['title'])` auch einen leeren
        // Titel durch, und `date` wurde völlig ungeprüft in eine VARCHAR(10)
        // geschrieben — ein zu langer Wert lief im Strict Mode in einen DB-Fehler.
        $date  = array_key_exists('date',  $data) ? $this->str($data, 'date')  : $notiz->getDate();
        $time  = array_key_exists('time',  $data) ? $this->str($data, 'time')  : (string) $notiz->getTime();
        $title = array_key_exists('title', $data) ? $this->str($data, 'title') : $notiz->getTitle();

        $error = $this->validate($date, $time, $title);
        if ($error !== null) {
            return $this->json(['error' => $error], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (array_key_exists('date',  $data)) $notiz->setDate($date);
        if (array_key_exists('time',  $data)) $notiz->setTime($time === '' ? null : $time);
        if (array_key_exists('title', $data)) $notiz->setTitle($title);

        if (array_key_exists('text', $data)) {
            $text = $this->str($data, 'text');
            $notiz->setText($text === '' ? null : $text);
        }

        if (array_key_exists('color', $data)) {
            $color = $this->str($data, 'color');
            if (!in_array($color, self::COLORS, true)) {
                return $this->json(['error' => 'color ist ungültig.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $notiz->setColor($color);
        }

        $this->repo->save($notiz);

        return $this->json($this->serializeOne($notiz, $tenant));
    }

    /**
     * Erwartet den Zielzustand im Body: {"done": true|false}. Früher war das ein
     * Toggle ohne Parameter — damit drehte ein Doppelklick oder ein Retry die
     * Änderung still wieder zurück, und "Alle gelesen" im Float-Panel konnte
     * bei zweimaligem Auslösen die halbe Liste erneut auf offen setzen.
     */
    #[Route('/{id}/done', name: 'admin_notizen_set_done', methods: ['PATCH'], requirements: ['id' => Requirement::UUID])]
    public function setDone(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        $notiz = $this->repo->findByIdAndTenant(Uuid::fromString($id), $tenant);
        if ($notiz === null) {
            return $this->json(['error' => 'Notiz nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $data = $this->decodeBody($request);

        if (!array_key_exists('done', $data) || !is_bool($data['done'])) {
            return $this->json(['error' => 'done muss true oder false sein.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $notiz->setDone($data['done']);
        $this->repo->save($notiz);

        return $this->json($this->serializeOne($notiz, $tenant));
    }

    #[Route('/{id}', name: 'admin_notizen_delete', methods: ['DELETE'], requirements: ['id' => Requirement::UUID])]
    public function delete(string $id, #[CurrentUser] User $user): JsonResponse
    {
        $tenant = $user->getTenant();
        if ($tenant === null) {
            return $this->json(['error' => 'Kein Tenant'], Response::HTTP_FORBIDDEN);
        }

        $notiz = $this->repo->findByIdAndTenant(Uuid::fromString($id), $tenant);
        if ($notiz === null) {
            return $this->json(['error' => 'Notiz nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $this->repo->delete($notiz);

        return $this->json(['ok' => true]);
    }

    /**
     * json_decode liefert bei Bodies wie `"foo"`, `42` oder `true` keinen
     * null-Wert, sondern einen Skalar. Der anschließende Array-Zugriff wäre in
     * PHP 8 ein TypeError — also ein 500er statt einer sauberen 422.
     */
    private function decodeBody(Request $request): array
    {
        $data = json_decode($request->getContent(), true);

        return is_array($data) ? $data : [];
    }

    /**
     * Holt einen Wert als getrimmten String. Arrays und Objekte aus dem JSON
     * ergeben dabei einen leeren String, statt in ein "Array to string
     * conversion" zu laufen.
     */
    private function str(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * Gemeinsame Prüfung für create und update. Gibt die Fehlermeldung zurück
     * oder null, wenn alles passt. Ein leerer `$time` bedeutet "ganzer Tag".
     */
    private function validate(string $date, string $time, string $title): ?string
    {
        if ($title === '') {
            return 'title ist ein Pflichtfeld.';
        }

        if (mb_strlen($title) > self::TITLE_MAX) {
            return sprintf('title darf höchstens %d Zeichen lang sein.', self::TITLE_MAX);
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            return 'date muss im Format YYYY-MM-DD vorliegen.';
        }

        if ($time !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            return 'time muss im Format HH:MM vorliegen.';
        }

        return null;
    }

    /**
     * Antwort für genau eine Notiz. Löst den Ersteller mit einer gezielten
     * Abfrage auf, statt — wie bisher — für einen einzigen Namen das komplette
     * Personal des Tenants zu laden.
     */
    private function serializeOne(Notiz $n, Tenant $tenant): array
    {
        $creator = $n->getCreatedBy();
        if ($creator === null) {
            return $this->serialize($n);
        }

        $staff = $this->staffRepo->findByTenantAndEmail($tenant, $creator->getEmail());

        return $this->serialize(
            $n,
            $staff === null ? [] : [strtolower($creator->getEmail()) => $staff],
        );
    }

    private function serialize(Notiz $n, array $staffByEmail = []): array
    {
        $createdBy = null;
        $creator   = $n->getCreatedBy();
        if ($creator !== null) {
            $email     = strtolower($creator->getEmail());
            $staff     = $staffByEmail[$email] ?? null;
            // Reihenfolge: Personalstammsatz, sonst der Name aus dem
            // Benutzerkonto, sonst der lokale Teil der E-Mail. Die vollständige
            // Adresse steht bewusst nicht mehr darin — sie landete sonst als
            // "Anzeigename" sichtbar auf jeder Notizkarte.
            $createdBy = [
                'name'           => $staff?->getName()
                    ?? $creator->getDisplayName()
                    ?? strtok($creator->getEmail(), '@'),
                'employeeNumber' => $staff?->getEmployeeNumber(),
            ];
        }

        return [
            'id'        => $n->getId()->toRfc4122(),
            'date'      => $n->getDate(),
            'time'      => $n->getTime(),
            'title'     => $n->getTitle(),
            'text'      => $n->getText() ?? '',
            'color'     => $n->getColor(),
            'done'      => $n->isDone(),
            'createdBy' => $createdBy,
            'createdAt' => $n->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
