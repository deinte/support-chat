<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Enums;

/**
 * What happened to a staff reply on the visitor's side, shown in Slack as a
 * reaction on that reply (`slack.receipts`).
 */
enum ReplyReceipt: string
{
    /** The visitor had the chat open and read it. */
    case Seen = 'seen';

    /** The visitor was gone, so it went out by mail. */
    case Mailed = 'mailed';

    /** The emoji name from config, without colons; null when switched off. */
    public function emoji(): ?string
    {
        $emoji = config("support-chat.slack.receipts.{$this->value}");

        return is_string($emoji) && $emoji !== '' ? trim($emoji, ':') : null;
    }
}
