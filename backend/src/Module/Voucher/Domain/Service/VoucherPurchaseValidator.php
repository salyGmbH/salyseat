<?php

declare(strict_types=1);

namespace App\Module\Voucher\Domain\Service;

/**
 * Serverseitige Prüfung einer ÖFFENTLICHEN Gutschein-Bestellung (Widget).
 *
 * Der Endpunkt ist anonym und legt bei Tenants ohne Stripe sofort einen aktiven
 * Gutschein an und verschickt Mails. Ohne Grenzen konnte jeder Gutscheine über
 * beliebige Beträge anlegen, überlange Texte speichern (DB-Fehler) und
 * Mails an frei gewählte Adressen auslösen. Die Admin-Anlage
 * (VoucherController im Admin) ist davon bewusst nicht betroffen.
 */
final class VoucherPurchaseValidator
{
    public const MIN_AMOUNT = 5.0;
    public const MAX_AMOUNT = 1000.0;

    private const MAX_NAME_LENGTH    = 255;
    private const MAX_MESSAGE_LENGTH = 500;

    /**
     * @param array<string, mixed> $data Request-Body
     *
     * @return array{amount: float, recipientName: string, buyerName: string, buyerEmail: string, recipientEmail: ?string, message: ?string}
     *
     * @throws \DomainException mit endkundentauglicher Meldung
     */
    public function validate(array $data): array
    {
        $rawAmount = $data['amount'] ?? null;
        if (!is_int($rawAmount) && !is_float($rawAmount) && !(is_string($rawAmount) && is_numeric($rawAmount))) {
            throw new \DomainException('Bitte gib einen gültigen Gutscheinwert an.');
        }

        $amount = round((float) $rawAmount, 2);
        if (!is_finite($amount) || $amount < self::MIN_AMOUNT || $amount > self::MAX_AMOUNT) {
            throw new \DomainException(sprintf(
                'Der Gutscheinwert muss zwischen %s € und %s € liegen.',
                number_format(self::MIN_AMOUNT, 0, ',', '.'),
                number_format(self::MAX_AMOUNT, 0, ',', '.'),
            ));
        }

        $recipientName = $this->text($data['recipientName'] ?? '');
        $buyerName     = $this->text($data['buyerName'] ?? '');
        $buyerEmail    = $this->text($data['buyerEmail'] ?? '');

        if ($recipientName === '' || $buyerName === '' || $buyerEmail === '') {
            throw new \DomainException('Bitte fülle alle Pflichtfelder aus.');
        }

        if (mb_strlen($recipientName) > self::MAX_NAME_LENGTH || mb_strlen($buyerName) > self::MAX_NAME_LENGTH) {
            throw new \DomainException('Die Namen sind zu lang.');
        }

        $buyerEmail = $this->email($buyerEmail, 'Bitte gib eine gültige E-Mail-Adresse an.');

        $recipientEmailRaw = $this->text($data['recipientEmail'] ?? '');
        $recipientEmail    = $recipientEmailRaw === ''
            ? null
            : $this->email($recipientEmailRaw, 'Die E-Mail-Adresse des Beschenkten ist ungültig.');

        $message = $this->text($data['message'] ?? '');
        if (mb_strlen($message) > self::MAX_MESSAGE_LENGTH) {
            throw new \DomainException(sprintf('Die persönliche Nachricht darf höchstens %d Zeichen lang sein.', self::MAX_MESSAGE_LENGTH));
        }

        return [
            'amount'         => $amount,
            'recipientName'  => $recipientName,
            'buyerName'      => $buyerName,
            'buyerEmail'     => $buyerEmail,
            'recipientEmail' => $recipientEmail,
            'message'        => $message === '' ? null : $message,
        ];
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private function email(string $value, string $errorMessage): string
    {
        if (mb_strlen($value) > self::MAX_NAME_LENGTH || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new \DomainException($errorMessage);
        }

        return $value;
    }
}
