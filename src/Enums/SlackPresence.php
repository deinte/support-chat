<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Enums;

enum SlackPresence: string
{
    case Active = 'active';
    case Away = 'away';

    /** Anything Slack answers other than `active` counts as away. */
    public static function fromSlack(mixed $presence): self
    {
        return $presence === 'active' ? self::Active : self::Away;
    }
}
