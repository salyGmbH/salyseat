<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Shift;

use App\Module\Shift\Domain\Datev\DatevExportSettings;
use App\Module\Shift\Domain\Datev\PayrollAggregator;
use App\Module\Shift\Domain\Datev\PayrollPeriod;
use App\Module\Shift\Domain\Entity\TimeClockEntry;
use App\Module\Shift\Infrastructure\Datev\DatevLodasFileWriter;
use App\Module\Tenant\Domain\Entity\Tenant;
use PHPUnit\Framework\TestCase;

/**
 * DATEV-Export der Zeiterfassung: Netto-Stunden, Monatszuordnung, Sperrgründe
 * und das LODAS-Dateiformat. Ein Fehler hier landet direkt in der Lohnabrechnung
 * — deshalb sind vor allem die "darf NICHT exportiert werden"-Fälle abgedeckt.
 */
final class DatevPayrollExportTest extends TestCase
{
    private const ANNA = '0190a000-0000-7000-8000-000000000001';
    private const BEN  = '0190a000-0000-7000-8000-000000000002';

    private Tenant $tenant;

    protected function setUp(): void
    {
        $this->tenant = new Tenant('Testrestaurant', 'testrestaurant');
    }

    // ── TimeClockEntry::netWorkedMinutes ────────────────────────────────────

    public function testNettoZeitZiehtPausenAb(): void
    {
        $entry = $this->shift(self::ANNA, '2026-12-10 09:00', '2026-12-10 17:30', [['12:00', '12:45']]);

        $this->assertSame(465, $entry->netWorkedMinutes()); // 8,5 Std. − 45 Min.
    }

    public function testOffenerEintragHatKeineNettoZeit(): void
    {
        $entry = new TimeClockEntry($this->tenant, self::ANNA, new \DateTimeImmutable('2026-12-10 12:00'));

        $this->assertNull($entry->netWorkedMinutes());
    }

    // ── DatevExportSettings ────────────────────────────────────────────────

    public function testPersonalnummernWerdenOhneFuehrendeNullenGespeichert(): void
    {
        $s = DatevExportSettings::create('1234567', '00042', '0100', [self::ANNA => '00014']);

        $this->assertSame('42', $s->getMandantenNr());
        $this->assertSame('100', $s->getLohnartStunden());
        $this->assertSame('14', $s->personnelNumberFor(self::ANNA));
    }

    public function testDoppeltePersonalnummerWirdAbgelehnt(): void
    {
        $this->expectException(\DomainException::class);
        // "14" und "014" sind in DATEV dieselbe Personalnummer.
        DatevExportSettings::create('1234567', '42', '100', [self::ANNA => '14', self::BEN => '014']);
    }

    public function testUngueltigeBeraternummerWirdAbgelehnt(): void
    {
        $this->expectException(\DomainException::class);
        DatevExportSettings::create('123', '42', '100', []);
    }

    public function testNichtNumerischePersonalnummerWirdAbgelehnt(): void
    {
        $this->expectException(\DomainException::class);
        DatevExportSettings::create('1234567', '42', '100', [self::ANNA => 'A14']);
    }

    public function testLeereWerteGeltenAlsNichtGesetzt(): void
    {
        $s = DatevExportSettings::create('', ' ', null, [self::ANNA => '']);

        $this->assertFalse($s->hasCompleteHeader());
        $this->assertNull($s->personnelNumberFor(self::ANNA));
    }

    public function testRoundTripUeberToArray(): void
    {
        $s = DatevExportSettings::create('1234567', '42', '100', [self::ANNA => '14']);

        $this->assertEquals($s, DatevExportSettings::fromArray($s->toArray()));
    }

    // ── PayrollPeriod ──────────────────────────────────────────────────────

    public function testMonatsgrenzen(): void
    {
        $p = PayrollPeriod::fromString('2026-12');

        $this->assertSame('2026-12-01 00:00:00', $p->start()->format('Y-m-d H:i:s'));
        $this->assertSame('2027-01-01 00:00:00', $p->endExclusive()->format('Y-m-d H:i:s'));
    }

    public function testUngueltigerMonatWirdAbgelehnt(): void
    {
        $this->expectException(\DomainException::class);
        PayrollPeriod::fromString('2026-13');
    }

    // ── PayrollAggregator ──────────────────────────────────────────────────

    public function testSummiertNettoMinutenProMitarbeiter(): void
    {
        $export = $this->aggregate([
            $this->shift(self::ANNA, '2026-12-05 10:00', '2026-12-05 18:00', [['13:00', '13:30']]), // 450
            $this->shift(self::ANNA, '2026-12-05 10:00', '2026-12-05 14:00'),                          // 240
            $this->shift(self::BEN,  '2026-12-05 17:00', '2026-12-05 23:10'),                          // 370
        ]);

        $this->assertTrue($export->isExportable(), implode(' ', $export->blockers));
        $this->assertCount(2, $export->lines);

        $anna = $export->lines[0];
        $this->assertSame('Anna', $anna->employeeName);
        $this->assertSame(2, $anna->entryCount);
        $this->assertSame(720, $anna->grossMinutes);
        $this->assertSame(30, $anna->pauseMinutes);
        $this->assertSame(690, $anna->netMinutes);
        $this->assertSame(11.5, $anna->netHours());

        $this->assertSame(6.17, $export->lines[1]->netHours()); // 370 Min. = 6,1666… Std.
    }

    public function testNachtschichtZaehltZumMonatDesCheckIns(): void
    {
        $export = $this->aggregate([
            // Beginnt im November → gehört NICHT in den Dezember-Export.
            $this->shift(self::ANNA, '2026-11-30 22:00', '2026-12-01 03:00'),
            // Beginnt am letzten Dezembertag, endet im Januar → komplett Dezember.
            $this->shift(self::BEN,  '2026-12-31 22:00', '2027-01-01 02:00'),
        ]);

        $this->assertCount(1, $export->lines);
        $this->assertSame(self::BEN, $export->lines[0]->employeeId);
        $this->assertSame(240, $export->lines[0]->netMinutes);
    }

    public function testOffeneSchichtBlockiertDenExport(): void
    {
        $open = new TimeClockEntry($this->tenant, self::BEN, new \DateTimeImmutable('2026-12-15 17:00'));

        $export = $this->aggregate([
            $this->shift(self::ANNA, '2026-12-05 10:00', '2026-12-05 18:00'),
            $open,
        ]);

        $this->assertFalse($export->isExportable());
        $this->assertStringContainsString('Ben', implode(' ', $export->blockers));
    }

    public function testFehlendePersonalnummerBlockiertDenExport(): void
    {
        $settings = DatevExportSettings::create('1234567', '42', '100', [self::ANNA => '14']);

        $export = $this->aggregate([
            $this->shift(self::ANNA, '2026-12-05 10:00', '2026-12-05 18:00'),
            $this->shift(self::BEN,  '2026-12-05 10:00', '2026-12-05 18:00'),
        ], $settings);

        $this->assertFalse($export->isExportable());
        $this->assertStringContainsString('Personalnummer fehlt für: Ben', implode(' ', $export->blockers));
    }

    public function testFehlendeKopfdatenBlockierenDenExport(): void
    {
        $settings = DatevExportSettings::create(null, '42', '100', [self::ANNA => '14', self::BEN => '15']);

        $export = $this->aggregate([$this->shift(self::ANNA, '2026-12-05 10:00', '2026-12-05 18:00')], $settings);

        $this->assertFalse($export->isExportable());
    }

    public function testLeererMonatBlockiertDenExport(): void
    {
        $this->assertFalse($this->aggregate([])->isExportable());
    }

    public function testLaufenderMonatUndUeberlangeSchichtErzeugenWarnungen(): void
    {
        $export = $this->aggregate(
            [$this->shift(self::ANNA, '2026-12-01 08:00', '2026-12-01 20:00')], // 12 Std. netto
            now: new \DateTimeImmutable('2026-12-05 12:00'),
        );

        $this->assertTrue($export->isExportable());
        $this->assertCount(2, $export->warnings);
    }

    public function testAutomatischBeendeteUngepruefteSchichtWarnt(): void
    {
        $auto = new TimeClockEntry($this->tenant, self::BEN, new \DateTimeImmutable('2026-12-03 07:00'));
        $auto->autoClose(new \DateTimeImmutable('2026-12-03 15:00'), TimeClockEntry::AUTO_CLOSE_PLANNED_END, new \DateTimeImmutable('2026-12-03 19:00'));

        $export = $this->aggregate([$this->shift(self::ANNA, '2026-12-05 10:00', '2026-12-05 18:00'), $auto]);

        $this->assertTrue($export->isExportable(), 'nur Warnung, kein Blocker — die Zeit ist plausibel gesetzt');
        $this->assertCount(1, $export->warnings);
        $this->assertStringContainsString('Ben am 03.12.2026', $export->warnings[0]);

        $auto->confirmReview('Chefin', new \DateTimeImmutable('2026-12-04 12:00'));
        $this->assertSame([], $this->aggregate([$auto])->warnings, 'nach Prüfung keine Warnung mehr');
    }

    // ── DatevLodasFileWriter ───────────────────────────────────────────────

    public function testLodasDateiformat(): void
    {
        $settings = $this->settings();
        $export   = $this->aggregate([
            $this->shift(self::ANNA, '2026-12-05 10:00', '2026-12-05 18:00', [['13:00', '13:30']]),
            $this->shift(self::BEN,  '2026-12-05 17:00', '2026-12-05 23:10'),
        ], $settings);

        $writer = new DatevLodasFileWriter();
        $file   = $writer->write($export, $settings);

        $expected = implode("\r\n", [
            '[Allgemein]',
            'Ziel=LODAS',
            'Version_SST=1.0',
            'BeraterNr=1234567',
            'MandantenNr=42',
            'Feldtrennzeichen=;',
            'Zahlenkomma=,',
            'Datumsformat=TT.MM.JJJJ',
            '',
            '[Satzbeschreibung]',
            '1;u_lod_bwd_buchung_standard;abrechnung_zeitraum#bwd;bs_wert_butab#bwd;bs_nr#bwd;la_eigene#bwd;pnr#bwd;',
            '',
            '[Bewegungsdaten]',
            '1;01.12.2026;7,50;1;100;14;',
            '1;01.12.2026;6,17;1;100;15;',
        ]) . "\r\n";

        $this->assertSame($expected, $file);
        $this->assertSame('DATEV_LODAS_42_2026-12.txt', $writer->fileName($export, $settings));
    }

    public function testWriterVerweigertBlockiertenExport(): void
    {
        $settings = DatevExportSettings::create('1234567', '42', '100', []);
        $export   = $this->aggregate([$this->shift(self::ANNA, '2026-12-05 10:00', '2026-12-05 18:00')], $settings);

        $this->expectException(\DomainException::class);
        (new DatevLodasFileWriter())->write($export, $settings);
    }

    // ── Lohnart je Mitarbeiter / vom Export ausnehmen ──────────────────────

    public function testAltesGespeichertesFormatOhneLohnartenBleibtLesbar(): void
    {
        $s = DatevExportSettings::fromArray([
            'berater_nr' => '1234567', 'mandanten_nr' => '42', 'lohnart_stunden' => '100',
            'personnel_numbers' => [self::ANNA => '14'],
        ]);

        $this->assertSame('100', $s->lohnartFor(self::ANNA));
        $this->assertFalse($s->isExcluded(self::ANNA));
    }

    public function testEigeneLohnartLandetInDerDatei(): void
    {
        $settings = DatevExportSettings::create('1234567', '42', '100', [self::ANNA => '14', self::BEN => '15'], [self::BEN => '0250']);
        $export   = $this->aggregate([
            $this->shift(self::ANNA, '2026-12-05 10:00', '2026-12-05 12:00'),
            $this->shift(self::BEN,  '2026-12-05 10:00', '2026-12-05 13:00'),
        ], $settings);

        $file = (new DatevLodasFileWriter())->write($export, $settings);

        $this->assertStringContainsString("1;01.12.2026;2,00;1;100;14;\r\n", $file);
        $this->assertStringContainsString("1;01.12.2026;3,00;1;250;15;\r\n", $file);
    }

    public function testAusgenommenerMitarbeiterFehltInDateiUndBlockiertNichts(): void
    {
        // Ben: festes Gehalt → ausgenommen, keine Personalnummer, sogar noch eingecheckt.
        $settings = DatevExportSettings::create('1234567', '42', '100', [self::ANNA => '14'], [], [self::BEN]);
        $open     = new TimeClockEntry($this->tenant, self::BEN, new \DateTimeImmutable('2026-12-05 17:00'));

        $export = $this->aggregate([
            $this->shift(self::ANNA, '2026-12-05 10:00', '2026-12-05 12:00'),
            $this->shift(self::BEN,  '2026-12-05 08:00', '2026-12-05 20:00'), // 12 Std. — keine Warnung für Ausgenommene
            $open,
        ], $settings);

        $this->assertTrue($export->isExportable(), implode(' ', $export->blockers));
        $this->assertSame([], $export->warnings);
        $this->assertCount(2, $export->lines);          // Vorschau zeigt Ben zur Info …
        $this->assertTrue($export->lines[1]->excluded);
        $this->assertCount(1, $export->exportedLines()); // … die Datei nicht.
        $this->assertSame(120, $export->totalNetMinutes());

        $file = (new DatevLodasFileWriter())->write($export, $settings);
        $this->assertStringNotContainsString(';15;', $file);
        $this->assertSame(1, substr_count($file, "1;01.12.2026;"));
    }

    public function testFehlendeLohnartBlockiertNurBetroffeneMitarbeiter(): void
    {
        // Keine Standard-Lohnart, nur Anna hat eine eigene.
        $settings = DatevExportSettings::create('1234567', '42', null, [self::ANNA => '14', self::BEN => '15'], [self::ANNA => '100']);

        $export = $this->aggregate([
            $this->shift(self::ANNA, '2026-12-05 10:00', '2026-12-05 12:00'),
            $this->shift(self::BEN,  '2026-12-05 10:00', '2026-12-05 12:00'),
        ], $settings);

        $this->assertFalse($export->isExportable());
        $this->assertStringContainsString('Lohnart fehlt für: Ben', implode(' ', $export->blockers));
    }

    public function testAlleAusgenommenBlockiert(): void
    {
        $settings = DatevExportSettings::create('1234567', '42', '100', [], [], [self::ANNA]);

        $export = $this->aggregate([$this->shift(self::ANNA, '2026-12-05 10:00', '2026-12-05 12:00')], $settings);

        $this->assertFalse($export->isExportable());
    }

    public function testUngueltigeEigeneLohnartWirdAbgelehnt(): void
    {
        $this->expectException(\DomainException::class);
        DatevExportSettings::create('1234567', '42', '100', [], [self::ANNA => '12345']);
    }

    // ── Mitarbeiter löschen ────────────────────────────────────────────────

    public function testWithoutEmployeeEntferntAlleAngabenNurDiesesMitarbeiters(): void
    {
        $s = DatevExportSettings::create('1234567', '42', '100', [self::ANNA => '14', self::BEN => '15'], [self::ANNA => '250'], [self::ANNA]);

        $this->assertTrue($s->hasEmployeeData(self::ANNA));
        $after = $s->withoutEmployee(self::ANNA);

        $this->assertFalse($after->hasEmployeeData(self::ANNA));
        $this->assertNull($after->personnelNumberFor(self::ANNA));
        $this->assertNull($after->customLohnartFor(self::ANNA));
        $this->assertFalse($after->isExcluded(self::ANNA));
        $this->assertSame('15', $after->personnelNumberFor(self::BEN));
        $this->assertSame('1234567', $after->getBeraterNr());
        $this->assertSame([self::ANNA => '14', self::BEN => '15'], $s->getPersonnelNumbers(), 'Original bleibt unverändert');
    }

    // ── Helpers ────────────────────────────────────────────────────────────

    private function settings(): DatevExportSettings
    {
        return DatevExportSettings::create('1234567', '42', '100', [self::ANNA => '14', self::BEN => '15']);
    }

    /** @param list<TimeClockEntry> $entries */
    private function aggregate(array $entries, ?DatevExportSettings $settings = null, ?\DateTimeImmutable $now = null): \App\Module\Shift\Domain\Datev\PayrollExport
    {
        return (new PayrollAggregator())->aggregate(
            PayrollPeriod::fromString('2026-12'),
            $settings ?? $this->settings(),
            $entries,
            [self::ANNA => 'Anna', self::BEN => 'Ben'],
            $now ?? new \DateTimeImmutable('2027-01-05 12:00'),
        );
    }

    /** @param list<array{0: string, 1: string}> $pauses Uhrzeiten am Tag des Check-ins */
    private function shift(string $employeeId, string $in, string $out, array $pauses = []): TimeClockEntry
    {
        $clockIn = new \DateTimeImmutable($in);
        $entry   = new TimeClockEntry($this->tenant, $employeeId, $clockIn);
        foreach ($pauses as [$start, $end]) {
            $entry->startPause(new \DateTimeImmutable($clockIn->format('Y-m-d') . ' ' . $start));
            $entry->endPause(new \DateTimeImmutable($clockIn->format('Y-m-d') . ' ' . $end));
        }
        $entry->clockOut(new \DateTimeImmutable($out));

        return $entry;
    }
}
