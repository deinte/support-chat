<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack;

final class Mrkdwn
{
    /** Escape text for Slack so it can neither format links nor mention anyone. */
    public static function escape(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /**
     * Flatten a staff message to plain text: `<url|label>` becomes
     * `label (url)`, mentions keep only their label, entities are decoded
     * and `:emoji:` names become the emoji itself.
     */
    public static function toPlainText(string $text): string
    {
        $text = (string) preg_replace_callback('/<([^<>]+)>/', function (array $match): string {
            [$target, $label] = array_pad(explode('|', $match[1], 2), 2, null);

            return match (true) {
                str_starts_with($target, '@') => $label !== null ? '@'.ltrim($label, '@') : '',
                str_starts_with($target, '#') => $label !== null ? '#'.ltrim($label, '#') : '',
                str_starts_with($target, '!') => $label ?? '@'.explode('^', substr($target, 1))[0],
                $label === null => self::stripMailto($target),
                default => $label === self::stripMailto($target) ? $label : "{$label} (".self::stripMailto($target).')',
            };
        }, $text);

        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[ \t]+\n/', "\n", $text);

        return trim(Emoji::toUnicode($text));
    }

    private static function stripMailto(string $target): string
    {
        return str_starts_with($target, 'mailto:') ? substr($target, 7) : $target;
    }
}
