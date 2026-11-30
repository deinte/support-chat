<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Enums;

enum AvailabilityStatus: string
{
    case Online = 'online';
    case Away = 'away';

    /** No indicator is shown at all. */
    case Unknown = 'unknown';
}
