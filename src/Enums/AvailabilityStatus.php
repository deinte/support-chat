<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Enums;

enum AvailabilityStatus: string
{
    case Online = 'online';
    case Away = 'away';

    /** Not at the screen, but notified of a new message and often back quickly. */
    case Reachable = 'reachable';

    /** No indicator is shown at all. */
    case Unknown = 'unknown';
}
