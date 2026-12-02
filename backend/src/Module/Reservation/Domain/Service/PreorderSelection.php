<?php

declare(strict_types=1);

namespace App\Module\Reservation\Domain\Service;

/**
 * Prüft die vom Gast im Widget gewählten Essenswünsche gegen die AKTUELLE
 * Speisekarte und normalisiert sie. Reine Logik ohne Infrastruktur (testbar).
 *
 * Regeln:
 *  - Gericht muss in der Speisekarte existieren (keine freien Namen/Preise vom Client).
 *  - Menge 1..MAX_PER_DISH, doppelte Einträge desselben Gerichts werden summiert.
 *  - Gesamtmenge höchstens MAX_PER_PERSON × Personenzahl — schützt die
 *    Küchen-Übersicht vor Spam-Buchungen ("500× Schnitzel"), lässt aber
 *    Vorspeise + Hauptgang + Dessert pro Person locker zu.
 */
final class PreorderSelection
{
    public const MAX_PER_DISH   = 20;
    public const MAX_PER_PERSON = 4;

    /**
     * @param array $selection Client-Eingabe: [{dish_id: string, quantity: int}, …]
     * @param array $sections  speisekarteKonfiguration.sections
     * @return list<array{dish_id: string, dish_name: string, section_title: ?string, price: ?string, quantity: int}>
     * @throws \DomainException mit endkundentauglicher Meldung
     */
    public static function normalize(array $selection, array $sections, int $partySize): array
    {
        $dishes = self::dishIndex($sections);

        $quantities = [];
        foreach ($selection as $row) {
            if (!is_array($row)) {
                throw new \DomainException('Ungültige Auswahl der Essenswünsche.');
            }
            $dishId   = trim((string) ($row['dish_id'] ?? ''));
            $quantity = $row['quantity'] ?? null;
            if ($dishId === '' || !is_int($quantity) || $quantity < 1) {
                throw new \DomainException('Ungültige Auswahl der Essenswünsche.');
            }
            if (!isset($dishes[$dishId])) {
                throw new \DomainException('Ein gewähltes Gericht ist nicht mehr auf der Speisekarte. Bitte Auswahl prüfen.');
            }
            $quantities[$dishId] = ($quantities[$dishId] ?? 0) + $quantity;
        }

        $total = 0;
        $items = [];
        foreach ($quantities as $dishId => $quantity) {
            if ($quantity > self::MAX_PER_DISH) {
                throw new \DomainException(sprintf('Pro Gericht sind höchstens %d Essenswünsche möglich.', self::MAX_PER_DISH));
            }
            $total += $quantity;
            $items[] = [
                'dish_id'       => (string) $dishId,
                'dish_name'     => $dishes[$dishId]['name'],
                'section_title' => $dishes[$dishId]['section'],
                'price'         => $dishes[$dishId]['price'],
                'quantity'      => $quantity,
            ];
        }

        if ($total > self::MAX_PER_PERSON * max(1, $partySize)) {
            throw new \DomainException('Es wurden mehr Essenswünsche gewählt, als für die Personenzahl sinnvoll ist.');
        }

        return $items;
    }

    /** @return array<string, array{name: string, section: ?string, price: ?string}> */
    private static function dishIndex(array $sections): array
    {
        $index = [];
        foreach ($sections as $section) {
            if (!is_array($section)) continue;
            $title = trim((string) ($section['title'] ?? '')) ?: null;
            foreach ($section['gerichte'] ?? [] as $g) {
                if (!is_array($g) || ($g['id'] ?? '') === '' || trim((string) ($g['name'] ?? '')) === '') continue;
                $price = trim((string) ($g['price'] ?? ''));
                $index[(string) $g['id']] = [
                    'name'    => mb_substr(trim((string) $g['name']), 0, 255),
                    'section' => $title !== null ? mb_substr($title, 0, 255) : null,
                    'price'   => $price !== '' ? mb_substr($price, 0, 32) : null,
                ];
            }
        }

        return $index;
    }
}
