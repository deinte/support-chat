<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Support;

final class MessageBody
{
    /**
     * Trimmed, line endings normalised, control characters (other than newline
     * and tab) removed, cut to `limits.message_length` characters.
     */
    public static function clean(mixed $body, bool $truncate = true): string
    {
        if (! is_string($body) || ! mb_check_encoding($body, 'UTF-8')) {
            return '';
        }

        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $body = trim((string) preg_replace('/(?![\n\t])\p{Cc}/u', '', $body));

        return $truncate ? mb_substr($body, 0, max(1, (int) config('support-chat.limits.message_length', 2000))) : $body;
    }
}
