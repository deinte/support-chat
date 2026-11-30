<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Enums;

enum MessageAuthor: string
{
    case Visitor = 'visitor';
    case Staff = 'staff';
    case System = 'system';
}
