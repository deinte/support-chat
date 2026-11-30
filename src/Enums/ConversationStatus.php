<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Enums;

enum ConversationStatus: string
{
    /** Waiting for staff. */
    case Open = 'open';

    /** Staff answered, waiting for the visitor. */
    case Waiting = 'waiting';

    case Closed = 'closed';
}
