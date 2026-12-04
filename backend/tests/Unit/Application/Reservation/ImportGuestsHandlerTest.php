<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Reservation;

use App\Module\Reservation\Application\Command\ImportGuests\GuestImportColumns;
use App\Module\Reservation\Application\Command\ImportGuests\ImportGuestsCommand;
use App\Module\Reservation\Application\Command\ImportGuests\ImportGuestsHandler;
use App\Module\Reservation\Domain\Entity\Guest;
use App\Module\Reservation\Infrastructure\Persistence\DoctrineGuestRepository;
use App\Module\Tenant\Domain\Entity\Tenant;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Gäste-Import: keine Dubletten, bestehende Gäste werden nur ERGÄNZT (nie
 * überschrieben), Werbe-Einwilligung nur mit ausdrücklicher Bestätigung, und
 * die Vorschau zählt exakt wie der echte Import, ohne etwas zu speichern.
 */
final class ImportGuestsHandlerTest extends TestCase
{
    private const MAPPING = [
        0 => GuestImportColumns::EMAIL,
        1 => GuestImportColumns::NAME,
        2 => GuestImportColumns::PHONE,
        3 => GuestImportColumns::GASTTYPEN,
        4 => GuestImportColumns::ALLERGIES,
        5 => GuestImportColumns::MARKETING_CONSENT,
    ];

    private Tenant $tenant;
    private EntityManagerInterface&MockObject $em;
    private Connection&MockObject $conn;
    private DoctrineGuestRepository&MockObject $guests;
    /** @var array<string, Guest> bereits vorhandene Gäste (E-Mail → Gast) */
    private array $existing = [];
    /** @var list<Guest> */
    private array $persisted = [];
    private int $flushes = 0;
    private bool $lockFree = true;

    protected function setUp(): void
    {
        $this->tenant = new Tenant('Testrestaurant', 'testrestaurant');
        $this->tenant->setUiSettings(['gasttypen' => [
            ['key' => 'stammgast', 'label' => 'Stammgast'],
            ['key' => 'vip',       'label' => 'VIP'],
        ]]);

        $this->conn = $this->createMock(Connection::class);
        $this->conn->method('fetchOne')->willReturnCallback(fn () => $this->lockFree ? 1 : 0);

        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method('find')->with(Tenant::class)->willReturn($this->tenant);
        $this->em->method('getConnection')->willReturn($this->conn);
        $this->em->method('wrapInTransaction')->willReturnCallback(fn (callable $fn) => $fn());
        $this->em->method('persist')->willReturnCallback(function (Guest $g) { $this->persisted[] = $g; });
        $this->em->method('flush')->willReturnCallback(function () { $this->flushes++; });

        $this->guests = $this->createMock(DoctrineGuestRepository::class);
        $this->guests->method('findByTenantAndEmails')->willReturnCallback(fn () => $this->existing);
    }

    /** @param list<list<string>> $rows */
    private function import(array $rows, bool $dryRun = false, bool $marketingConsent = false): \App\Module\Reservation\Application\Command\ImportGuests\ImportGuestsResult
    {
        $handler = new ImportGuestsHandler($this->em, $this->guests, new NullLogger());

        return $handler(new ImportGuestsCommand($this->tenant->getId()->toRfc4122(), $rows, self::MAPPING, $dryRun, $marketingConsent));
    }

    private function existingGuest(string $email, string $name): Guest
    {
        return $this->existing[$email] = new Guest($this->tenant, $name, $email);
    }

    // ── Neue Gäste ───────────────────────────────────────────────────────

    public function testNeuerGastWirdAngelegt(): void
    {
        $result = $this->import([['Anna@Example.de', 'Anna Berg', '', 'Stammgast', 'Nüsse', '']]);

        self::assertSame(1, $result->created);
        self::assertCount(1, $this->persisted);
        $g = $this->persisted[0];
        self::assertSame('anna@example.de', $g->getEmail(), 'E-Mail kleingeschrieben');
        self::assertSame('Anna Berg', $g->getName());
        self::assertSame(['stammgast'], $g->getGasttypen(), 'Label → Key aus den Einstellungen');
        self::assertSame('Nüsse', $g->getAllergies());
        self::assertSame(1, $this->flushes);
    }

    public function testOhneBestaetigungKeineWerbeMails(): void
    {
        $result = $this->import([['a@example.de', 'A', '', '', '', 'ja']]); // Spalte sagt "ja", Nutzer hat nicht bestätigt

        self::assertTrue($this->persisted[0]->isMarketingOptOut());
        self::assertSame(0, $result->marketingAllowed);
    }

    public function testMitBestaetigungWerbeMailsAusserBeiNein(): void
    {
        $result = $this->import([
            ['a@example.de', 'A', '', '', '', ''],
            ['b@example.de', 'B', '', '', '', 'nein'],
        ], marketingConsent: true);

        self::assertFalse($this->persisted[0]->isMarketingOptOut());
        self::assertTrue($this->persisted[1]->isMarketingOptOut(), '"nein" in der Zeile schränkt die Bestätigung ein');
        self::assertSame(1, $result->marketingAllowed);
    }

    // ── Bestehende Gäste ────────────────────────────────────────────────

    public function testBestehenderGastWirdNurErgaenztNieUeberschrieben(): void
    {
        $guest = $this->existingGuest('anna@example.de', 'Anna Berg');
        $guest->setPhone('+491709999999');
        $guest->setGasttypen(['vip']);
        $guest->setMarketingOptOut(true);

        $result = $this->import([['anna@example.de', 'Anna Müller', '0170 1234567', 'Stammgast', 'Gluten', 'ja']], marketingConsent: true);

        self::assertSame(0, $result->created);
        self::assertSame(1, $result->updated);
        self::assertSame([], $this->persisted, 'kein zweiter Datensatz');
        self::assertSame('Anna Berg', $guest->getName(), 'Name bleibt');
        self::assertSame('+491709999999', $guest->getPhone(), 'Telefon bleibt');
        self::assertSame('Gluten', $guest->getAllergies(), 'leeres Feld wird ergänzt');
        self::assertSame(['vip', 'stammgast'], $guest->getGasttypen(), 'Gasttypen kommen dazu');
        self::assertTrue($guest->isMarketingOptOut(), 'Werbe-Einstellung bestehender Gäste bleibt unverändert');
    }

    public function testBestehenderGastOhneNeueDatenBleibtUnveraendert(): void
    {
        $guest = $this->existingGuest('anna@example.de', 'Anna Berg');
        $guest->setGasttypen(['stammgast']);

        $result = $this->import([['anna@example.de', 'Anna Müller', '', 'Stammgast', '', '']]);

        self::assertSame(1, $result->unchanged);
        self::assertSame(0, $result->updated);
        self::assertSame('Anna Berg', $guest->getName());
    }

    // ── Dubletten und fehlerhafte Zeilen ────────────────────────────────

    public function testDoppelteEmailInDerDateiNurEinmal(): void
    {
        $result = $this->import([
            ['anna@example.de', 'Anna Berg', '', '', '', ''],
            ['ANNA@example.de ', 'Anna B.', '', '', '', ''],
        ]);

        self::assertSame(1, $result->created);
        self::assertCount(1, $this->persisted);
        self::assertSame('Anna Berg', $this->persisted[0]->getName(), 'erste Zeile gilt');
        self::assertSame(1, $result->skipped);
        self::assertSame(3, $result->errors[0]['row'], 'Zeilennummer wie in Excel (Kopfzeile = 1)');
        self::assertStringContainsString('Zeile 2', $result->errors[0]['message']);
    }

    public function testFehlerhafteZeilenWerdenUebersprungenRestImportiert(): void
    {
        $result = $this->import([
            ['', 'Ohne Mail', '', '', '', ''],
            ['kein-at-zeichen', 'Kaputt', '', '', '', ''],
            ['', '', '', '', '', ''],   // Leerzeile: weder Fehler noch gezählt
            ['ok@example.de', 'Okay', '', '', '', ''],
        ]);

        self::assertSame(3, $result->rows);
        self::assertSame(2, $result->skipped);
        self::assertSame(1, $result->created);
        self::assertSame([2, 3], array_column($result->errors, 'row'));
    }

    public function testNurFehlerhafteZeilenSpeichertNichts(): void
    {
        $this->conn->expects(self::never())->method('fetchOne');

        $result = $this->import([['kaputt', 'X', '', '', '', '']]);

        self::assertSame(0, $result->created);
        self::assertSame(0, $this->flushes);
    }

    // ── Vorschau ────────────────────────────────────────────────────────

    public function testVorschauZaehltGleichSpeichertAberNichts(): void
    {
        $this->existingGuest('alt@example.de', 'Alt');
        $rows = [
            ['neu@example.de', 'Neu', '', '', '', ''],
            ['alt@example.de', 'Alt', '', 'VIP', '', ''],
        ];
        $this->em->expects(self::never())->method('wrapInTransaction');
        $this->conn->expects(self::never())->method('fetchOne'); // kein Import-Lock für die Vorschau

        $preview = $this->import($rows, dryRun: true);

        self::assertTrue($preview->dryRun);
        self::assertSame(1, $preview->created);
        self::assertSame(1, $preview->updated);
        self::assertSame([], $this->persisted);
        self::assertSame(0, $this->flushes);
        self::assertSame([], $this->existing['alt@example.de']->getGasttypen(), 'bestehender Gast in der Vorschau nicht verändert');
        self::assertSame('neu@example.de', $preview->sample[0]['email']);
    }

    // ── Gleichzeitigkeit ────────────────────────────────────────────────

    public function testLaufenderImportBlockiertZweitenImport(): void
    {
        $this->lockFree = false;

        try {
            $this->import([['a@example.de', 'A', '', '', '', '']]);
            self::fail('Zweiter Import muss abgelehnt werden');
        } catch (\DomainException $e) {
            self::assertStringContainsString('bereits ein Import', $e->getMessage());
        }
        self::assertSame([], $this->persisted);
    }

    public function testGleichzeitigAngelegterGastRolltZurueckUndGibtLockFrei(): void
    {
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method('find')->willReturn($this->tenant);
        $this->em->method('getConnection')->willReturn($this->conn);
        $this->em->method('wrapInTransaction')->willThrowException($this->createStub(UniqueConstraintViolationException::class));
        $this->conn->expects(self::once())->method('executeStatement')->with(self::stringContains('RELEASE_LOCK'));

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Es wurde nichts gespeichert');
        $this->import([['a@example.de', 'A', '', '', '', '']]);
    }
}
