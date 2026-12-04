<?php

declare(strict_types=1);

namespace App\Module\Pos\Domain;

/**
 * Zugangsdaten der Kassenschnittstelle (Add-on "pos") eines Tenants.
 *
 * Kasse Speedy (mtMax) verlangt für den Cloud-/REST-Zugang drei Werte:
 *  - accountName:     Name des Netzwerk-Sync-Kontos (Format E-Mail), in der Kasse
 *                     unter Einstellungen → Netzwerkkopplung angelegt
 *  - accountPassword: Passwort dieses Kontos
 *  - apiKey:          "credential string", stellt mtMax auf Anfrage aus
 *                     (support@mtmax.de, nur mit Kontoname — ohne Passwort)
 *
 * Secrets (Passwort, API-Key) verlassen das Backend nie im Klartext — siehe
 * masked(). Beim Speichern gilt: ein Secret, das NICHT mitgeschickt wird, bleibt
 * unverändert. Bewusst nicht wie bei PMS ("enthält * → unverändert"): ein echtes
 * Passwort darf ein * enthalten und würde dort stillschweigend verworfen.
 */
final class PosCredentials
{
    public const PROVIDERS = ['speedy'];

    private function __construct(
        public readonly string $provider,
        public readonly string $accountName,
        public readonly string $accountPassword,
        public readonly string $apiKey,
    ) {}

    /** Gespeicherte Konfiguration (Tenant::getPosConfig()) → Objekt; null wenn nichts eingerichtet ist. */
    public static function fromStored(?array $config): ?self
    {
        if (empty($config['provider'])) {
            return null;
        }

        return new self(
            provider:        (string) $config['provider'],
            accountName:     (string) ($config['accountName'] ?? ''),
            accountPassword: (string) ($config['accountPassword'] ?? ''),
            apiKey:          (string) ($config['apiKey'] ?? ''),
        );
    }

    /**
     * Eingabe aus dem Admin mit dem bisherigen Stand zusammenführen.
     * Leerer provider → null (Verbindung trennen, alle Zugangsdaten löschen).
     *
     * @throws \DomainException bei unbekanntem Anbieter oder ungültigem Kontonamen
     */
    public static function fromInput(array $input, ?self $existing): ?self
    {
        $provider = trim((string) ($input['provider'] ?? ''));
        if ($provider === '') {
            return null;
        }
        if (!in_array($provider, self::PROVIDERS, true)) {
            throw new \DomainException('Dieses Kassensystem wird nicht unterstützt.');
        }

        // Anbieterwechsel: alte Secrets gehören zum alten System — nicht übernehmen.
        $keep = $existing !== null && $existing->provider === $provider ? $existing : null;

        $accountName = array_key_exists('accountName', $input)
            ? trim((string) $input['accountName'])
            : ($keep?->accountName ?? '');

        if ($accountName !== '' && filter_var($accountName, FILTER_VALIDATE_EMAIL) === false) {
            throw new \DomainException('Bitte den Kontonamen als E-Mail-Adresse angeben (wie in der Kasse unter Netzwerkkopplung angelegt).');
        }

        $secret = static function (string $key) use ($input, $keep): string {
            if (!array_key_exists($key, $input) || $input[$key] === null) {
                return $keep?->{$key} ?? '';
            }
            // Passwort nicht trimmen — Leerzeichen können Teil davon sein. API-Key schon
            // (wird typischerweise aus einer Mail kopiert, oft mit Zeilenumbruch).
            return $key === 'apiKey' ? trim((string) $input[$key]) : (string) $input[$key];
        };

        return new self(
            provider:        $provider,
            accountName:     $accountName,
            accountPassword: $secret('accountPassword'),
            apiKey:          $secret('apiKey'),
        );
    }

    /** Alle drei Werte vorhanden — erst dann kann eine Verbindung aufgebaut werden. */
    public function isComplete(): bool
    {
        return $this->accountName !== '' && $this->accountPassword !== '' && $this->apiKey !== '';
    }

    /** Zum Speichern am Tenant. */
    public function toArray(): array
    {
        return [
            'provider'        => $this->provider,
            'accountName'     => $this->accountName,
            'accountPassword' => $this->accountPassword,
            'apiKey'          => $this->apiKey,
        ];
    }

    /**
     * Für die Anzeige im Admin: Passwort gar nicht, API-Key nur mit den letzten
     * 4 Zeichen (zum Wiedererkennen, welcher Key hinterlegt ist).
     */
    public function masked(): array
    {
        $key = $this->apiKey;

        return [
            'provider'           => $this->provider,
            'accountName'        => $this->accountName,
            'accountPasswordSet' => $this->accountPassword !== '',
            'apiKeySet'          => $key !== '',
            'apiKeyHint'         => strlen($key) > 8 ? '…' . substr($key, -4) : null,
            'complete'           => $this->isComplete(),
        ];
    }
}
