<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Pos;

use App\Module\Pos\Domain\Exception\PosProtocolException;
use App\Module\Pos\Infrastructure\Speedy\SpeedyReadClient;
use PHPUnit\Framework\TestCase;

/** Nur-Lesen-Garantie und Antwort-Parsing des Speedy-Clients (ohne Netzwerk). */
final class SpeedyReadClientTest extends TestCase
{
    public function testRequestIstReinLesend(): void
    {
        $body = SpeedyReadClient::buildReadRequest('sd_receipts', ['ReceiptID'], [['ReceiptType', '=', 0]], 500, 'cursor-1');

        $spec = $body['syncData']['sd_receipts'];
        self::assertTrue($spec['serverData']);
        self::assertArrayNotHasKey('clientData', $spec);
        self::assertSame(['sd_receipts' => 'cursor-1'], $body['lastSyncDateTimes']);
    }

    public function testLimitWirdAufServergrenzeBegrenzt(): void
    {
        $body = SpeedyReadClient::buildReadRequest('sd_receipts', [], [], 10_000, null);

        self::assertSame(500, $body['syncData']['sd_receipts']['selectLimit']);
        self::assertArrayNotHasKey('lastSyncDateTimes', $body);
    }

    public function testSchreibanteilWirdAbgewiesen(): void
    {
        $this->expectException(\LogicException::class);
        SpeedyReadClient::assertReadOnly(['syncData' => ['sd_products' => ['serverData' => true, 'clientData' => [['ProductID' => '1']]]]]);
    }

    public function testNichtLesenderRequestWirdAbgewiesen(): void
    {
        $this->expectException(\LogicException::class);
        SpeedyReadClient::assertReadOnly(['syncData' => ['sd_products' => ['serverData' => false]]]);
    }

    public function testParsenUebernimmtGueltigeUndVerwirftKaputteZeilen(): void
    {
        $result = SpeedyReadClient::parseReceipts([
            'syncData' => ['sd_receipts' => ['serverData' => [
                [
                    'ReceiptID' => '1451870000000013', 'ChangedDateTimeUTC' => '2026-12-05 10:00:00.123',
                    'ReceiptDateTime' => '2026-12-05 12:00:00.000', 'ReceiptStatusID' => '3', 'ReceiptType' => '0',
                    'ReceiptNumber' => '42', 'AmountSumNet' => '10.084034', 'AmountSumGross' => '12.000000',
                    'PaymentMethod' => '', 'CustomerID' => '-1', 'CashboxName' => 'Theke',
                ],
                ['ReceiptID' => 'abc'],                                         // ungültige ID
                ['ReceiptID' => '7', 'ReceiptType' => '2', 'ReceiptStatusID' => '3'], // Einlage, kein Umsatz
            ]]],
            'lastSyncDateTimes' => ['sd_receipts' => '2026-12-05 10:00:00.123456'],
        ]);

        self::assertSame('2026-12-05 10:00:00.123456', $result->cursor);
        self::assertSame(3, $result->returned);
        self::assertSame(2, $result->skipped);
        self::assertCount(1, $result->rows);

        $row = $result->rows[0];
        self::assertSame('1451870000000013', $row->externalId); // 16 Stellen, nicht gerundet
        self::assertSame('12.0000', $row->amountGross);
        self::assertSame('10.0840', $row->amountNet);
        self::assertNull($row->posCustomerId);  // -1 = kein Kunde/Tisch
        self::assertNull($row->paymentMethod);  // leer = bar
        self::assertSame('2026-12-05 12:00:00', $row->receiptAt->format('Y-m-d H:i:s'));
    }

    public function testFehlendesDeltaMerkmalIstProtokollfehler(): void
    {
        $this->expectException(PosProtocolException::class);
        SpeedyReadClient::parseReceipts(['syncData' => ['sd_receipts' => ['serverData' => []]]]);
    }
}
