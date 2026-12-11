<?php

declare(strict_types=1);

namespace Deinte\SupportChat;

use Deinte\SupportChat\Contracts\Availability;
use Deinte\SupportChat\Enums\AvailabilityStatus;
use Deinte\SupportChat\Events\ConversationUpdated;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Feature state, copy and asset URLs. */
final class SupportChat
{
    public const COOKIE = 'support_chat_visitor';

    /** Set by the mailed continue link: the conversation it opened, by public id. */
    public const CONTINUE_COOKIE = 'support_chat_continue';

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

    /** The markup carries nothing visitor-specific; the widget boots per page. */
    public static function deferred(): bool
    {
        return config('support-chat.boot') === 'deferred';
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

    /** Report a failing broadcaster at most this often; every failure is still logged. */
    public const BROADCAST_REPORT_SECONDS = 3600;

    /**
     * Tells the visitor's open widget to fetch now, when broadcasting is on. Best
     * effort: a websocket server that is down must never lose a reply, the
     * widget's poll picks it up instead. A failure is logged every time and
     * reported (once an hour) so error tracking alerts: until the websocket
     * server is fixed, replies only arrive by polling.
     */
    public static function nudge(string $conversationPublicId): void
    {
        if (! config('support-chat.broadcast.enabled')) {
            return;
        }

        try {
            broadcast(new ConversationUpdated($conversationPublicId));
        } catch (Throwable $exception) {
            Log::warning('Support chat: could not broadcast the conversation update', [
                'error' => $exception->getMessage(),
                'conversation' => $conversationPublicId,
            ]);

            // Without a working cache, report every failure rather than none.
            if (rescue(fn () => Cache::add('support-chat:broadcast-failed', true, self::BROADCAST_REPORT_SECONDS), true, false)) {
                report($exception);
            }
        }
    }

    /**
     * Seconds after the widget's last check-in that the visitor still counts as
     * online for staff: the presence window, or the slowest poll when that is
     * longer, plus a margin so a visitor on the page does not flicker off and on.
     */
    public static function onlineSeconds(): int
    {
        $presence = (int) config('support-chat.live.presence_seconds', 45);
        $slowestPoll = (int) config('support-chat.timing.poll_max_seconds', 60);

        return max(1, $presence, $slowestPoll) + 15;
    }

    /**
     * The emoji (without colons) on the thread starter while the visitor is
     * online; null when switched off. A host config published before 2.4 has no
     * `slack.presence` key (its `slack` array replaces the package's), so a
     * missing key means the default, and only an explicit null switches it off.
     */
    public static function presenceEmoji(): ?string
    {
        $emoji = config('support-chat.slack.presence', 'large_green_circle');

        return is_string($emoji) && $emoji !== '' ? trim($emoji, ':') : null;
    }

    public static function queue(): ?string
    {
        $queue = config('support-chat.queue');

        return is_string($queue) && $queue !== '' ? $queue : null;
    }
}
