<?php

declare(strict_types=1);

namespace App\Module\Pos\Infrastructure\Speedy;

use App\Module\Pos\Domain\Exception\PosAuthException;
use App\Module\Pos\Domain\Exception\PosProtocolException;
use App\Module\Pos\Domain\Exception\PosTransientException;
use App\Module\Pos\Domain\Gateway\PosReadClientInterface;
use App\Module\Pos\Domain\Gateway\PosReadResult;
use App\Module\Pos\Domain\Gateway\PosReceiptRow;

/**
 * Kasse Speedy (mtMax) — Server-API 4.4, Endpunkt syncDataReadWrite.
 *
 * NUR LESEN: Der Endpunkt kann auch schreiben (clientData). Der Request-Body
 * wird deshalb ausschließlich in buildReadRequest() aus einer festen Liste
 * lesender Schlüssel gebaut und vor dem Senden geprüft (assertReadOnly) —
 * es gibt keinen Weg, über diese Klasse Daten in die Kasse zu schreiben.
 * Die receipt/create|update-Endpunkte werden bewusst nicht angebunden.
 *
 * Zugangsdaten stehen laut API in der URL (credential, accountName,
 * accountPasswd als URL-sicheres Base64). Die URL wird daher nie geloggt und
 * Fehlermeldungen werden bereinigt (sanitize()).
 */
final class SpeedyReadClient implements PosReadClientInterface
{
    public const BASE_URL = 'https://kassenspeicher.de/server/service/syncDataReadWrite';

    /** Server-Grenze laut Doku: max. 500 Zeilen pro Tabelle und Aufruf. */
    public const MAX_LIMIT = 500;

    private const TABLE_RECEIPTS = 'sd_receipts';

    /** Nur Verkaufsbelege (ReceiptType 0) — Einlagen/Entnahmen/Lagerbelege sind kein Umsatz. */
    private const RECEIPT_TYPE_SALE = 0;

    /** Nur benötigte Spalten anfordern — kleinere Antworten, weniger Last beim Anbieter. */
    private const RECEIPT_FIELDS = [
        'ReceiptID', 'ChangedDateTimeUTC', 'ReceiptDateTime', 'ReceiptStatusID', 'ReceiptType',
        'ReceiptNumber', 'AmountSumNet', 'AmountSumGross', 'PaymentMethod', 'CustomerID', 'CashboxName',
    ];

    /** Erlaubte Schlüssel je Tabelle im Request — alles andere (v. a. clientData) ist verboten. */
    private const READ_KEYS = ['serverData', 'selectLimit', 'selectFields', 'selectCond'];

    private const CONNECT_TIMEOUT = 10;
    private const TOTAL_TIMEOUT   = 45;
    /** Schutz vor unerwartet riesigen Antworten (500 Belegköpfe sind wenige hundert KB). */
    private const MAX_RESPONSE_BYTES = 20 * 1024 * 1024;

    public function __construct(
        private readonly string $accountName,
        private readonly string $accountPassword,
        private readonly string $credential,
        private readonly string $baseUrl = self::BASE_URL,
    ) {}

    public function readReceipts(?string $cursor, ?\DateTimeImmutable $since, int $limit): PosReadResult
    {
        $limit = max(1, min($limit, self::MAX_LIMIT));

        $conditions = [['ReceiptType', '=', self::RECEIPT_TYPE_SALE]];
        // Erstabruf ohne Delta-Merkmal liefert sonst die ganze Historie (Jahre) —
        // nur einen überschaubaren Zeitraum holen. Danach läuft alles per Delta.
        if ($cursor === null && $since !== null) {
            $conditions[] = ['ReceiptDateTime', '>=', $since->format('Y-m-d H:i:s')];
        }

        $body     = self::buildReadRequest(self::TABLE_RECEIPTS, self::RECEIPT_FIELDS, $conditions, $limit, $cursor);
        $response = $this->post($body);

        return self::parseReceipts($response);
    }

    /**
     * Request-Body für einen reinen Lesezugriff (eine Tabelle).
     * Öffentlich + statisch, damit der Unit-Test die Nur-Lesen-Garantie prüfen kann.
     */
    public static function buildReadRequest(string $table, array $fields, array $conditions, int $limit, ?string $cursor): array
    {
        $body = [
            'syncData' => [
                $table => [
                    'serverData'   => true,
                    'selectLimit'  => max(1, min($limit, self::MAX_LIMIT)),
                    'selectFields' => array_values($fields),
                    'selectCond'   => array_values($conditions),
                ],
            ],
        ];
        // Delta-Merkmal genau so zurückgeben, wie der Server es geliefert hat (Doku:
        // "Do not interpret or modify this string").
        if ($cursor !== null) {
            $body['lastSyncDateTimes'] = [$table => $cursor];
        }

        self::assertReadOnly($body);

        return $body;
    }

    /** Letzte Absicherung vor dem Senden: kein Schreibanteil im Request. */
    public static function assertReadOnly(array $body): void
    {
        foreach ($body['syncData'] ?? [] as $table => $spec) {
            if (!is_array($spec) || array_diff(array_keys($spec), self::READ_KEYS) !== []) {
                throw new \LogicException("Kassen-Request für {$table} enthält nicht-lesende Schlüssel — abgebrochen.");
            }
            if (($spec['serverData'] ?? null) !== true) {
                throw new \LogicException("Kassen-Request für {$table} ist kein Lesezugriff — abgebrochen.");
            }
        }
        if (array_diff(array_keys($body), ['syncData', 'lastSyncDateTimes']) !== []) {
            throw new \LogicException('Kassen-Request enthält unbekannte Schlüssel — abgebrochen.');
        }
    }

    /**
     * Antwort prüfen und in anbieterneutrale Zeilen übersetzen. Unvollständige
     * Zeilen werden übersprungen (gezählt), nicht der ganze Abruf verworfen —
     * eine kaputte Zeile darf den Sync nicht dauerhaft blockieren.
     *
     * @throws PosProtocolException wenn die Struktur nicht der Doku entspricht
     */
    public static function parseReceipts(array $response): PosReadResult
    {
        $table  = self::TABLE_RECEIPTS;
        $cursor = $response['lastSyncDateTimes'][$table] ?? null;
        if (!is_string($cursor) || $cursor === '') {
            throw new PosProtocolException('Antwort der Kasse enthält kein Delta-Merkmal (lastSyncDateTimes) — API geändert?');
        }

        $data = $response['syncData'][$table]['serverData'] ?? [];
        if (!is_array($data)) {
            throw new PosProtocolException('Antwort der Kasse enthält keine Belegliste (syncData.serverData).');
        }

        $rows    = [];
        $skipped = 0;
        foreach ($data as $raw) {
            $row = is_array($raw) ? self::toRow($raw) : null;
            if ($row === null) {
                $skipped++;
                continue;
            }
            $rows[] = $row;
        }

        return new PosReadResult($rows, $cursor, count($data), $skipped);
    }

    private static function toRow(array $r): ?PosReceiptRow
    {
        $id = self::idString($r['ReceiptID'] ?? null);
        if ($id === null) {
            return null;
        }
        // Falls der Server den Typ-Filter ignoriert: Nicht-Verkaufsbelege verwerfen.
        if (isset($r['ReceiptType']) && (int) $r['ReceiptType'] !== self::RECEIPT_TYPE_SALE) {
            return null;
        }

        $status = filter_var($r['ReceiptStatusID'] ?? null, FILTER_VALIDATE_INT);
        $at     = self::dateTime($r['ReceiptDateTime'] ?? null);
        $chg    = self::dateTime($r['ChangedDateTimeUTC'] ?? null, utc: true);
        $net    = self::decimal($r['AmountSumNet'] ?? '0');
        $gross  = self::decimal($r['AmountSumGross'] ?? '0');
        if ($status === false || $at === null || $chg === null || $net === null || $gross === null) {
            return null;
        }

        return new PosReceiptRow(
            externalId:    $id,
            receiptNumber: self::text($r['ReceiptNumber'] ?? null, 50),
            status:        $status,
            receiptAt:     $at,
            changedAtUtc:  $chg,
            amountNet:     $net,
            amountGross:   $gross,
            paymentMethod: self::text($r['PaymentMethod'] ?? null, 50),
            posCustomerId: self::idString($r['CustomerID'] ?? null),
            cashboxName:   self::text($r['CashboxName'] ?? null, 50),
        );
    }

    /** bigint-IDs bleiben Strings; -1 bedeutet in Speedy "keine". */
    private static function idString(mixed $v): ?string
    {
        $s = is_int($v) ? (string) $v : (is_string($v) ? trim($v) : null);

        return $s !== null && preg_match('/^\d{1,20}$/', $s) === 1 ? $s : null;
    }

    private static function decimal(mixed $v): ?string
    {
        $s = is_int($v) || is_float($v) ? (string) $v : (is_string($v) ? trim($v) : null);
        if ($s === null || preg_match('/^-?\d{1,9}(\.\d{1,6})?$/', $s) !== 1) {
            return null;
        }
        // Auf 4 Nachkommastellen (Spalte decimal(13,4)) — String-Arithmetik, kein float.
        [$int, $frac] = array_pad(explode('.', $s, 2), 2, '');

        return $int . '.' . str_pad(substr($frac, 0, 4), 4, '0');
    }

    private static function dateTime(mixed $v, bool $utc = false): ?\DateTimeImmutable
    {
        if (!is_string($v) || $v === '') {
            return null;
        }
        // Speedy liefert "Y-m-d H:i:s.v" bzw. ohne Millisekunden.
        $tz = $utc ? new \DateTimeZone('UTC') : null;
        $d  = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', $v, $tz)
            ?: \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $v, $tz);

        return $d ?: null;
    }

    private static function text(mixed $v, int $max): ?string
    {
        if (!is_string($v) || trim($v) === '') {
            return null;
        }

        return mb_substr(trim($v), 0, $max);
    }

    private function post(array $body): array
    {
        $url = $this->baseUrl . '?' . http_build_query([
            'credential'    => $this->credential,
            'accountName'   => $this->accountName,
            // Laut Doku "encoded in URL-safe base64"
            'accountPasswd' => strtr(base64_encode($this->accountPassword), '+/', '-_'),
        ]);

        $received = '';
        $headers  = [];
        $ch       = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT        => self::TOTAL_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false, // Umleitung würde die Zugangsdaten an ein anderes Ziel tragen
            CURLOPT_USERAGENT      => 'Salyseat-POS-Reader/1.0',
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
            // Antwort selbst sammeln, um bei Übergröße abbrechen zu können.
            CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$received): int {
                $received .= $chunk;

                return strlen($received) > self::MAX_RESPONSE_BYTES ? 0 : strlen($chunk);
            },
        ]);

        $ok     = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errNo  = curl_errno($ch);
        $error  = curl_error($ch);
        curl_close($ch);

        if ($ok === false || $errNo !== 0) {
            if ($errNo === CURLE_WRITE_ERROR) {
                throw new PosProtocolException('Antwort der Kasse ist ungewöhnlich groß — Abruf abgebrochen.');
            }
            throw new PosTransientException('Kasse nicht erreichbar: ' . $this->sanitize($error));
        }

        // Fehlertext steht bei Speedy teils im HTTP-Header, teils im Body.
        $detail = $this->sanitize(mb_substr($headers['x-error'] ?? $headers['error'] ?? strip_tags($received), 0, 200));

        if ($status === 401 || $status === 403) {
            throw new PosAuthException("Zugangsdaten abgelehnt (HTTP {$status}). {$detail}");
        }
        if ($status === 429) {
            $retry = isset($headers['retry-after']) && ctype_digit($headers['retry-after']) ? (int) $headers['retry-after'] : null;
            throw new PosTransientException('Kasse meldet zu viele Anfragen (HTTP 429).', $retry);
        }
        if ($status >= 500) {
            throw new PosTransientException("Kasse meldet Serverfehler (HTTP {$status}). {$detail}");
        }
        if ($status !== 200) {
            throw new PosProtocolException("Unerwartete Antwort der Kasse (HTTP {$status}). {$detail}");
        }

        try {
            // IDs bleiben als String erhalten, auch falls der Server sie unquotiert schickt.
            $json = json_decode($received, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            throw new PosProtocolException('Antwort der Kasse ist kein gültiges JSON. ' . $detail);
        }
        if (!is_array($json)) {
            throw new PosProtocolException('Antwort der Kasse hat ein unerwartetes Format.');
        }

        return $json;
    }

    /** Zugangsdaten aus Meldungen entfernen (z. B. falls cURL oder der Server die URL zitiert). */
    private function sanitize(string $text): string
    {
        $text = preg_replace('/(credential|accountName|accountPasswd)=[^&\s]*/i', '$1=***', $text) ?? '';
        foreach ([$this->credential, $this->accountPassword, rawurlencode($this->accountName), $this->accountName] as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, '***', $text);
            }
        }

        return trim($text);
    }
}
