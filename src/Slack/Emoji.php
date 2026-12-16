<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack;

/**
 * Slack sends emoji in message text as `:name:` (and a skin tone as a second
 * `:skin-tone-N:` right after). This turns the standard ones into Unicode so
 * the widget, the reply mail and the host app show the emoji itself. Custom
 * workspace emoji have no Unicode form and stay as written.
 */
final class Emoji
{
    private const PATTERN = "/:([a-z0-9_+'-]+):(?::(skin-tone-[2-6]):)?/";

    /** @var array<string, string>|null */
    private static ?array $map = null;

    public static function toUnicode(string $text): string
    {
        if (! str_contains($text, ':')) {
            return $text;
        }

        return (string) preg_replace_callback(self::PATTERN, function (array $match): string {
            [$whole, $name] = $match;
            $tone = $match[2] ?? null;
            $map = self::map();

            if ($tone !== null && isset($map["{$name}::{$tone}"])) {
                return $map["{$name}::{$tone}"];
            }

            if (! isset($map[$name])) {
                return $whole;
            }

            return $map[$name].($tone !== null ? ($map[$tone] ?? '') : '');
        }, $text);
    }

    /** @return array<string, string> */
    private static function map(): array
    {
        return self::$map ??= require dirname(__DIR__, 2).'/resources/emoji/slack.php';
    }
}
