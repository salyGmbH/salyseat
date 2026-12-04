<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Pos;

use App\Module\Pos\Domain\PosCredentials;
use PHPUnit\Framework\TestCase;

final class PosCredentialsTest extends TestCase
{
    private function stored(): PosCredentials
    {
        return PosCredentials::fromStored([
            'provider'        => 'speedy',
            'accountName'     => 'kasse@restaurant.de',
            'accountPassword' => 'geheim*123',
            'apiKey'          => 'abcdefghijkl1234',
        ]);
    }

    public function testFehlendeSecretsBleibenErhalten(): void
    {
        $c = PosCredentials::fromInput(['provider' => 'speedy', 'accountName' => 'kasse@restaurant.de'], $this->stored());

        self::assertSame('geheim*123', $c->accountPassword);
        self::assertSame('abcdefghijkl1234', $c->apiKey);
        self::assertTrue($c->isComplete());
    }

    public function testPasswortMitSternWirdUebernommen(): void
    {
        // Bei PMS würde ein Wert mit * als "maskiert" verworfen — hier nicht.
        $c = PosCredentials::fromInput(['provider' => 'speedy', 'accountPassword' => '**neu**'], $this->stored());

        self::assertSame('**neu**', $c->accountPassword);
    }

    public function testApiKeyWirdGetrimmtPasswortNicht(): void
    {
        $c = PosCredentials::fromInput([
            'provider' => 'speedy', 'accountPassword' => ' pw ', 'apiKey' => " key-xyz\n",
        ], null);

        self::assertSame(' pw ', $c->accountPassword);
        self::assertSame('key-xyz', $c->apiKey);
    }

    public function testLeererProviderTrennt(): void
    {
        self::assertNull(PosCredentials::fromInput(['provider' => ''], $this->stored()));
    }

    public function testUnbekannterProviderWirdAbgelehnt(): void
    {
        $this->expectException(\DomainException::class);
        PosCredentials::fromInput(['provider' => 'orderbird'], null);
    }

    public function testKontonameMussEmailSein(): void
    {
        $this->expectException(\DomainException::class);
        PosCredentials::fromInput(['provider' => 'speedy', 'accountName' => 'keine-mail'], null);
    }

    public function testMaskedGibtKeineSecretsHeraus(): void
    {
        $m = $this->stored()->masked();

        self::assertArrayNotHasKey('accountPassword', $m);
        self::assertArrayNotHasKey('apiKey', $m);
        self::assertTrue($m['accountPasswordSet']);
        self::assertSame('…1234', $m['apiKeyHint']);
        self::assertStringNotContainsString('geheim', json_encode($m));
    }

    public function testUnvollstaendigOhneApiKey(): void
    {
        $c = PosCredentials::fromInput([
            'provider' => 'speedy', 'accountName' => 'kasse@restaurant.de', 'accountPassword' => 'pw',
        ], null);

        self::assertFalse($c->isComplete());
        self::assertFalse($c->masked()['complete']);
    }
}
