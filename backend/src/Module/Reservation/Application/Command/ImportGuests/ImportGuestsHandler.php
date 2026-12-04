<?php

declare(strict_types=1);

namespace App\Module\Reservation\Application\Command\ImportGuests;

use App\Module\Reservation\Domain\Entity\Guest;
use App\Module\Reservation\Infrastructure\Persistence\DoctrineGuestRepository;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Gäste-Import aus CSV (Kunden → Import).
 *
 * Vorschau und Import laufen durch DENSELBEN Code — dryRun entscheidet nur, ob am
 * Ende gespeichert wird. So zeigt die Vorschau exakt, was passieren wird.
 *
 * Regeln:
 *  - Pflicht ist nur die E-Mail (Gäste sind pro Tenant über die E-Mail eindeutig).
 *  - Neue Gäste: angelegt. Bestehende Gäste: nur LEERE Felder werden ergänzt,
 *    Gasttypen/Hinweise kommen dazu — vorhandene Werte werden nie überschrieben.
 *  - Zähler (Reservierungen, No-Shows, Umsatz, letzter Besuch) werden NICHT
 *    importiert: sie müssen zu echten Reservierungen passen, sonst stimmen
 *    Statistik und No-Show-Auto-Sperre nicht mehr.
 *  - Doppelte E-Mail in der Datei: erste Zeile gilt, weitere werden gemeldet.
 *  - Werbe-Mails (Rückgewinnung): neue Gäste bekommen marketingOptOut = true,
 *    außer der Nutzer bestätigt ausdrücklich, dass Einwilligungen vorliegen
 *    (§ 7 UWG — ohne Nachweis abmahnfähig). Eine Spalte "Einwilligung" kann das
 *    pro Gast nur EINSCHRÄNKEN ("nein"), nie ohne die Bestätigung erteilen.
 *    Bei bestehenden Gästen bleibt die Einstellung unverändert.
 *
 * Concurrency: ein Import pro Tenant gleichzeitig (Named Lock, z. B. Doppelklick).
 * Legt währenddessen eine Online-Buchung denselben Gast an, greift der Unique-Index
 * (tenant_id, email) → Transaktion wird zurückgerollt, nichts halb importiert;
 * ein erneuter Import ergänzt dann nur noch.
 */
final class ImportGuestsHandler
{
    private const FLUSH_EVERY = 500;
    private const SAMPLE_ROWS = 5;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DoctrineGuestRepository $guests,
        private readonly LoggerInterface $logger,
    ) {}

    /** @throws \DomainException bei laufendem Import oder Konflikt beim Speichern */
    public function __invoke(ImportGuestsCommand $cmd): ImportGuestsResult
    {
        $tenant = $this->em->find(Tenant::class, Uuid::fromString($cmd->tenantId));
        if ($tenant === null) {
            throw new \DomainException('Mandant nicht gefunden.');
        }

        $settings = $tenant->getUiSettings() ?? [];
        $parser   = new GuestImportRowParser(
            is_array($settings['gasttypen'] ?? null) ? $settings['gasttypen'] : [],
            is_array($settings['hinweise'] ?? null) ? $settings['hinweise'] : [],
        );

        $result = new ImportGuestsResult($cmd->dryRun);

        // ── 1. Zeilen prüfen, Dubletten innerhalb der Datei erkennen ──
        /** @var array<string, array{row: int, data: GuestImportRow}> $valid */
        $valid = [];
        foreach ($cmd->rows as $i => $cells) {
            $rowNo = $i + 2;   // +1 Kopfzeile, +1 weil Excel ab 1 zählt
            if ($cells === [] || implode('', $cells) === '') {
                continue;      // Leerzeile — kein Fehler, nicht gezählt
            }
            $result->rows++;

            try {
                $row = $parser->parse($cells, $cmd->mapping);
            } catch (\DomainException $e) {
                $result->error($rowNo, $e->getMessage());
                continue;
            }

            if (isset($valid[$row->email])) {
                $result->error($rowNo, sprintf('E-Mail %s steht bereits in Zeile %d — übersprungen.', $row->email, $valid[$row->email]['row']));
                continue;
            }
            $valid[$row->email] = ['row' => $rowNo, 'data' => $row];

            foreach ($row->warnings as $w) {
                $result->warning($rowNo, $w);
            }
            if (count($result->sample) < self::SAMPLE_ROWS) {
                $result->sample[] = [
                    'email'    => $row->email,
                    'name'     => $row->name !== '' ? $row->name : null,
                    'phone'    => $row->phone,
                    'birthday' => $row->birthday?->format('Y-m-d'),
                ];
            }
        }

        if ($valid === []) {
            return $result;
        }

        // ── 2. Anwenden (bei dryRun nur zählen) ──
        $lockName = 'guest_import:' . $tenant->getId()->toRfc4122();
        $conn     = $this->em->getConnection();
        if (!$cmd->dryRun && (int) $conn->fetchOne('SELECT GET_LOCK(?, 0)', [$lockName]) !== 1) {
            throw new \DomainException('Es läuft bereits ein Import. Bitte kurz warten und die Kundenliste neu laden.');
        }

        try {
            $apply = function () use ($cmd, $tenant, $valid, $result): void {
                $existing = $this->guests->findByTenantAndEmails($tenant->getId(), array_keys($valid));
                $pending  = 0;

                foreach ($valid as $email => ['data' => $row]) {
                    $guest = $existing[$email] ?? null;

                    if ($guest === null) {
                        $result->created++;
                        $allowMarketing = $cmd->marketingConsent && $row->marketingConsent !== false;
                        if ($allowMarketing) {
                            $result->marketingAllowed++;
                        }
                        if ($cmd->dryRun) {
                            continue;
                        }
                        $guest = new Guest($tenant, $row->name, $row->email);
                        $guest->setMarketingOptOut(!$allowMarketing);
                        self::fill($guest, $row);
                        $this->em->persist($guest);
                    } else {
                        // Erst prüfen, dann (nur im echten Lauf) schreiben — Vorschau zählt gleich
                        if (!self::wouldChange($guest, $row)) {
                            $result->unchanged++;
                            continue;
                        }
                        $result->updated++;
                        if ($cmd->dryRun) {
                            continue;
                        }
                        self::fill($guest, $row);
                    }

                    if (++$pending >= self::FLUSH_EVERY) {
                        $this->em->flush();
                        $pending = 0;
                    }
                }

                if (!$cmd->dryRun) {
                    $this->em->flush();
                }
            };

            if ($cmd->dryRun) {
                $apply();
            } else {
                $this->em->wrapInTransaction($apply);
            }
        } catch (UniqueConstraintViolationException) {
            throw new \DomainException('Während des Imports wurde ein Gast gleichzeitig angelegt (z. B. durch eine Online-Buchung). Es wurde nichts gespeichert — bitte den Import erneut starten.');
        } finally {
            if (!$cmd->dryRun) {
                try {
                    $conn->executeStatement('DO RELEASE_LOCK(?)', [$lockName]);
                } catch (\Throwable) {
                    // Verbindung nach Fehler evtl. weg — Lock fällt dann mit der Session
                }
            }
        }

        if (!$cmd->dryRun) {
            $this->logger->info('Gäste-Import', [
                'tenantId'         => $cmd->tenantId,
                'rows'             => $result->rows,
                'created'          => $result->created,
                'updated'          => $result->updated,
                'skipped'          => $result->skipped,
                'marketingConsent' => $cmd->marketingConsent,
            ]);
        }

        return $result;
    }

    /** Nur leere Felder setzen; Gasttypen/Hinweise vereinigen. */
    private static function fill(Guest $g, GuestImportRow $r): void
    {
        if ($g->getName() === '' && $r->name !== '')      { $g->setName($r->name); }
        if ($g->getPhone() === null && $r->phone !== null) { $g->setPhone($r->phone); }
        if ($g->getBirthday() === null && $r->birthday !== null)       { $g->setBirthday($r->birthday); }
        if ($g->getWeddingDate() === null && $r->weddingDate !== null) { $g->setWeddingDate($r->weddingDate); }
        if (($g->getAllergies() ?? '') === '' && $r->allergies !== null)         { $g->setAllergies($r->allergies); }
        if (($g->getInternalNotes() ?? '') === '' && $r->internalNotes !== null) { $g->setInternalNotes($r->internalNotes); }

        $typen = array_values(array_unique([...$g->getGasttypen(), ...$r->gasttypen]));
        if ($typen !== $g->getGasttypen()) { $g->setGasttypen($typen); }
        $hinw = array_values(array_unique([...$g->getHinweise(), ...$r->hinweise]));
        if ($hinw !== $g->getHinweise()) { $g->setHinweise($hinw); }
    }

    private static function wouldChange(Guest $g, GuestImportRow $r): bool
    {
        return ($g->getName() === '' && $r->name !== '')
            || ($g->getPhone() === null && $r->phone !== null)
            || ($g->getBirthday() === null && $r->birthday !== null)
            || ($g->getWeddingDate() === null && $r->weddingDate !== null)
            || (($g->getAllergies() ?? '') === '' && $r->allergies !== null)
            || (($g->getInternalNotes() ?? '') === '' && $r->internalNotes !== null)
            || array_diff($r->gasttypen, $g->getGasttypen()) !== []
            || array_diff($r->hinweise, $g->getHinweise()) !== [];
    }
}
