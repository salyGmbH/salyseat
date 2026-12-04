<?php

declare(strict_types=1);

namespace App\Module\Shift\Application;

final class TimeClockEntryNotFound extends \DomainException
{
    public function __construct()
    {
        parent::__construct('Eintrag nicht gefunden.');
    }
}
