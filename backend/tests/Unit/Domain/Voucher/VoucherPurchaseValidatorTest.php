<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Voucher;

use App\Module\Voucher\Domain\Service\VoucherPurchaseValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VoucherPurchaseValidatorTest extends TestCase
{
    private VoucherPurchaseValidator $v;

    protected function setUp(): void
    {
        $this->v = new VoucherPurchaseValidator();
    }

    /** @return array<string, mixed> */
    private function valid(array $override = []): array
    {
        return array_merge([
            'amount'         => 50,
            'recipientName'  => 'Erika Mustermann',
            'buyerName'      => 'Max Mustermann',
            'buyerEmail'     => 'max@example.com',
            'recipientEmail' => 'erika@example.com',
            'message'        => 'Alles Gute!',
        ], $override);
    }

    public function testValidPurchaseIsNormalized(): void
    {
        $r = $this->v->validate($this->valid(['amount' => '49.999', 'message' => '  Hallo  ', 'recipientEmail' => '']));

        self::assertSame(50.0, $r['amount']);
        self::assertSame('Hallo', $r['message']);
        self::assertNull($r['recipientEmail']);
    }

    public function testEmptyMessageBecomesNull(): void
    {
        self::assertNull($this->v->validate($this->valid(['message' => '   ']))['message']);
    }

    #[DataProvider('badAmounts')]
    public function testRejectsBadAmounts(mixed $amount): void
    {
        $this->expectException(\DomainException::class);
        $this->v->validate($this->valid(['amount' => $amount]));
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function badAmounts(): iterable
    {
        yield 'null'            => [null];
        yield 'Text'            => ['abc'];
        yield 'Array'           => [[1000]];
        yield 'Null Euro'       => [0];
        yield 'negativ'         => [-50];
        yield 'unter Minimum'   => [4.99];
        yield 'über Maximum'    => [1000.01];
        yield 'eine Milliarde'  => [1_000_000_000];
        yield 'wissenschaftlich' => ['1e9'];
        yield 'INF'             => [INF];
        yield 'NAN'             => [NAN];
    }

    public function testBoundaryAmountsAreAccepted(): void
    {
        self::assertSame(5.0, $this->v->validate($this->valid(['amount' => 5]))['amount']);
        self::assertSame(1000.0, $this->v->validate($this->valid(['amount' => 1000]))['amount']);
    }

    #[DataProvider('badFields')]
    public function testRejectsBadFields(array $override, string $messagePart): void
    {
        try {
            $this->v->validate($this->valid($override));
        } catch (\DomainException $e) {
            self::assertStringContainsString($messagePart, $e->getMessage());

            return;
        }
        self::fail('Ungültige Eingabe wurde akzeptiert.');
    }

    /** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
    public static function badFields(): iterable
    {
        yield 'Empfängername fehlt'     => [['recipientName' => ''], 'Pflichtfelder'];
        yield 'Käufername fehlt'        => [['buyerName' => '  '], 'Pflichtfelder'];
        yield 'Käufer-E-Mail fehlt'     => [['buyerEmail' => ''], 'Pflichtfelder'];
        yield 'Name kein String'        => [['buyerName' => ['x']], 'Pflichtfelder'];
        yield 'Name zu lang'            => [['buyerName' => str_repeat('a', 256)], 'zu lang'];
        yield 'Käufer-E-Mail ungültig'  => [['buyerEmail' => 'kein-mail'], 'E-Mail'];
        yield 'Header-Injection'        => [['buyerEmail' => "a@b.de\r\nBcc: x@y.de"], 'E-Mail'];
        yield 'Empfänger-E-Mail ungültig' => [['recipientEmail' => 'foo@'], 'Beschenkten'];
        yield 'Nachricht zu lang'       => [['message' => str_repeat('x', 501)], '500 Zeichen'];
    }

    public function testMessageAtLimitIsAccepted(): void
    {
        $r = $this->v->validate($this->valid(['message' => str_repeat('ä', 500)]));
        self::assertSame(500, mb_strlen((string) $r['message']));
    }
}
