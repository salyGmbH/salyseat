<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Reservation;

use App\Module\Reservation\Application\Command\ImportGuests\GuestImportColumns;
use App\Module\Reservation\Application\Command\ImportGuests\GuestImportRowParser;
use App\Module\Reservation\Infrastructure\Import\GuestCsvReader;
use PHPUnit\Framework\TestCase;

final class GuestImportTest extends TestCase
{
    // ── CSV lesen ──

    public function testReadsSemicolonUtf8WithBom(): void
    {
        $csv = GuestCsvReader::read("\xEF\xBB\xBFE-Mail;Name\nmax@test.de;Müller\n\n");

        self::assertSame(';', $csv['delimiter']);
        self::assertSame(['E-Mail', 'Name'], $csv['headers']);
        self::assertSame([['max@test.de', 'Müller']], $csv['rows']);
    }

    public function testConvertsWindows1252(): void
    {
        $csv = GuestCsvReader::read("email,name\r\nmax@test.de," . "M\xFCller\r\n");

        self::assertSame(',', $csv['delimiter']);
        self::assertSame('Müller', $csv['rows'][0][1]);
    }

    public function testQuotedFieldWithDelimiterAndNewline(): void
    {
        $csv = GuestCsvReader::read("email;notiz\nmax@test.de;\"Fenster; ruhig\nbitte\"\n");

        self::assertSame("Fenster; ruhig\nbitte", $csv['rows'][0][1]);
    }

    public function testEmptyFileIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        GuestCsvReader::read("   \n");
    }

    // ── Spalten ──

    public function testDetectsGermanAndEnglishHeaders(): void
    {
        $mapping = GuestImportColumns::detect(['E-Mail-Adresse', 'Vorname', 'Nachname', 'Handy', 'Geburtsdatum', 'Unverträglichkeiten', 'Irgendwas']);

        self::assertSame([
            0 => GuestImportColumns::EMAIL,
            1 => GuestImportColumns::FIRST_NAME,
            2 => GuestImportColumns::LAST_NAME,
            3 => GuestImportColumns::PHONE,
            4 => GuestImportColumns::BIRTHDAY,
            5 => GuestImportColumns::ALLERGIES,
        ], $mapping);
    }

    public function testSanitizeRequiresEmail(): void
    {
        $this->expectException(\DomainException::class);
        GuestImportColumns::sanitize(['0' => 'name'], 2);
    }

    public function testSanitizeDropsUnknownFieldsAndIndexes(): void
    {
        self::assertSame([0 => 'email'], GuestImportColumns::sanitize(['0' => 'email', '1' => 'hack', '9' => 'name'], 2));
    }

    public function testSanitizeRejectsDuplicateField(): void
    {
        $this->expectException(\DomainException::class);
        GuestImportColumns::sanitize(['0' => 'email', '1' => 'email'], 2);
    }

    // ── Zeilen ──

    private function parser(): GuestImportRowParser
    {
        return new GuestImportRowParser(
            [['key' => 'stammgast', 'label' => 'Stammgast'], ['key' => 'vip', 'label' => 'VIP']],
            [['key' => 'rollstuhl', 'label' => 'Rollstuhl']],
            new \DateTimeImmutable('2026-12-05'),
        );
    }

    public function testEmailIsTheOnlyRequiredField(): void
    {
        $row = $this->parser()->parse(['  Max@Test.DE '], [0 => 'email']);

        self::assertSame('max@test.de', $row->email);
        self::assertSame('', $row->name);
        self::assertNull($row->marketingConsent);
        self::assertSame([], $row->warnings);
    }

    public function testInvalidEmailRejectsRow(): void
    {
        $this->expectException(\DomainException::class);
        $this->parser()->parse(['kein-mail'], [0 => 'email']);
    }

    public function testPlaceholderEmailRejected(): void
    {
        $this->expectException(\DomainException::class);
        $this->parser()->parse(['admin+abc@noemail.local'], [0 => 'email']);
    }

    public function testFirstAndLastNameAreCombined(): void
    {
        $row = $this->parser()->parse(['a@b.de', 'Max', 'Müller'], [0 => 'email', 1 => 'first_name', 2 => 'last_name']);
        self::assertSame('Max Müller', $row->name);
    }

    public function testDatesInCommonFormats(): void
    {
        $p = $this->parser();
        self::assertSame('1985-10-03', $p->parse(['a@b.de', '03.10.1985'], [0 => 'email', 1 => 'birthday'])->birthday?->format('Y-m-d'));
        self::assertSame('1985-10-03', $p->parse(['a@b.de', '1985-10-03'], [0 => 'email', 1 => 'birthday'])->birthday?->format('Y-m-d'));
        self::assertSame('1985-10-03', $p->parse(['a@b.de', '3.10.85'], [0 => 'email', 1 => 'birthday'])->birthday?->format('Y-m-d'));
        self::assertSame('2001-10-03', $p->parse(['a@b.de', '03.10.01'], [0 => 'email', 1 => 'birthday'])->birthday?->format('Y-m-d'));
        self::assertSame('1985-10-03', $p->parse(['a@b.de', '03.10.1985 00:00:00'], [0 => 'email', 1 => 'birthday'])->birthday?->format('Y-m-d'));
    }

    public function testInvalidDateIsWarningNotError(): void
    {
        $row = $this->parser()->parse(['a@b.de', '31.02.1985'], [0 => 'email', 1 => 'birthday']);

        self::assertNull($row->birthday);
        self::assertCount(1, $row->warnings);
    }

    public function testFutureBirthdayIsDropped(): void
    {
        $row = $this->parser()->parse(['a@b.de', '01.01.2030'], [0 => 'email', 1 => 'birthday']);
        self::assertNull($row->birthday);
    }

    public function testTagsMatchLabelsOrKeysAndSkipUnknown(): void
    {
        $row = $this->parser()->parse(['a@b.de', 'stammgast, VIP; Stamgast', 'Rollstuhl'], [0 => 'email', 1 => 'gasttypen', 2 => 'hinweise']);

        self::assertSame(['stammgast', 'vip'], $row->gasttypen);
        self::assertSame(['rollstuhl'], $row->hinweise);
        self::assertCount(1, $row->warnings);   // "Stamgast" unbekannt
    }

    public function testConsentValues(): void
    {
        $p = $this->parser();
        $map = [0 => 'email', 1 => 'marketing_consent'];
        self::assertTrue($p->parse(['a@b.de', 'Ja'], $map)->marketingConsent);
        self::assertFalse($p->parse(['a@b.de', 'nein'], $map)->marketingConsent);
        self::assertNull($p->parse(['a@b.de', ''], $map)->marketingConsent);

        $unclear = $p->parse(['a@b.de', 'vielleicht'], $map);
        self::assertFalse($unclear->marketingConsent);
        self::assertCount(1, $unclear->warnings);
    }
}
