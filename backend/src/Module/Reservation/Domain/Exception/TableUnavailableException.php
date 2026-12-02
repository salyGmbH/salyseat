<?php

declare(strict_types=1);

namespace App\Module\Reservation\Domain\Exception;

/**
 * Der gewünschte Tisch/Raum ist im Zeitraum belegt oder gesperrt. Eigene Klasse
 * (statt einer bloßen \DomainException), damit die API dafür 409 Conflict
 * liefern kann statt einer allgemeinen Fehlermeldung.
 */
final class TableUnavailableException extends \DomainException {}
