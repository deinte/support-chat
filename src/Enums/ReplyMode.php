<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Enums;

enum ReplyMode: string
{
    /** The visitor is still on the page and wrote recently: the widget shows the reply. */
    case Live = 'live';

    /** The visitor has left or wrote long ago: the reply is mailed after a grace period. */
    case Async = 'async';
}
