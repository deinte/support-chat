<?php

declare(strict_types=1);

namespace Deinte\SupportChat;

use Deinte\SupportChat\Contracts\Availability;
use Deinte\SupportChat\Enums\AvailabilityStatus;

/** Feature state, copy and asset URLs. */
final class SupportChat
{
    public const COOKIE = 'support_chat_visitor';

    /** @var array<string, string> */
    private static array $hashes = [];

    public static function enabled(): bool
    {
        return (bool) config('support-chat.enabled');
    }

    /** The three Slack values the bridge cannot work without are present. */
    public static function configured(): bool
    {
        return filled(config('support-chat.slack.bot_token'))
            && filled(config('support-chat.slack.signing_secret'))
            && filled(config('support-chat.slack.channel'));
    }

    public static function active(): bool
    {
        return self::enabled() && self::configured();
    }

    /**
     * Every widget, error and mail string: the package lang file for the current
     * locale, overridden key by key by `support-chat.copy`.
     *
     * @return array<string, string>
     */
    public static function copy(): array
    {
        $defaults = trans('support-chat::support-chat');

        $copy = array_merge(
            is_array($defaults) ? $defaults : [],
            (array) config('support-chat.copy', []),
        );

        return array_filter($copy, is_string(...));
    }

    /** @param  array<string, string|int>  $replace */
    public static function text(string $key, array $replace = []): string
    {
        $text = self::copy()[$key] ?? '';

        foreach ($replace as $name => $value) {
            $text = str_replace(':'.$name, (string) $value, $text);
        }

        return $text;
    }

    public static function availability(): AvailabilityStatus
    {
        $manual = config('support-chat.availability.manual');

        if (is_bool($manual)) {
            return $manual ? AvailabilityStatus::Online : AvailabilityStatus::Away;
        }

        return app(Availability::class)->status();
    }

    /** @param  'js'|'css'  $type */
    public static function assetPath(string $type): string
    {
        return dirname(__DIR__)."/resources/{$type}/widget.{$type}";
    }

    /**
     * Content hash of a widget file, or null while the file does not exist.
     *
     * @param  'js'|'css'  $type
     */
    public static function assetHash(string $type): ?string
    {
        $path = self::assetPath($type);

        if (! is_file($path)) {
            return null;
        }

        $key = $path.'@'.filemtime($path);

        return self::$hashes[$key] ??= substr((string) hash_file('sha256', $path), 0, 16);
    }

    /** @param  'js'|'css'  $type */
    public static function assetUrl(string $type): ?string
    {
        $hash = self::assetHash($type);

        return $hash === null ? null : route('support-chat.asset', ['file' => "widget.{$hash}.{$type}"]);
    }

    /** Where the continue link (and its expired page) lands, with the widget opened. */
    public static function continueTarget(): string
    {
        $target = (string) config('support-chat.continue.redirect_to', '/');

        return url($target.(str_contains($target, '?') ? '&' : '?').'support-chat=open');
    }

    public static function queue(): ?string
    {
        $queue = config('support-chat.queue');

        return is_string($queue) && $queue !== '' ? $queue : null;
    }
}
