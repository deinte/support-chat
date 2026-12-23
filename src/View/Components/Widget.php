<?php

declare(strict_types=1);

namespace Deinte\SupportChat\View\Components;

use Deinte\SupportChat\Actions\ResolveConversation;
use Deinte\SupportChat\Contracts\ContextProvider;
use Deinte\SupportChat\Data\VisitorContext;
use Deinte\SupportChat\Http\Controllers\BootController;
use Deinte\SupportChat\Models\ProactiveState;
use Deinte\SupportChat\Support\PageMatcher;
use Deinte\SupportChat\SupportChat;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\View\Component;

/**
 * `<x-support-chat::widget />`: the root element with the JSON bootstrap and the
 * deferred script. Renders nothing unless the feature is active.
 *
 * With `support-chat.boot` set to `deferred` the bootstrap holds only what is the
 * same for every visitor (endpoints, copy, theme), so the markup is safe on
 * response-cached pages and single-page apps; the widget fetches the rest from
 * {@see BootController} per page.
 */
final class Widget extends Component
{
    /** The copy keys the widget reads; everything else in the lang file stays server-side. */
    public const COPY_KEYS = [
        'bubble_label', 'greeting', 'online', 'away', 'reachable', 'close', 'dismiss', 'send', 'placeholder',
        'you', 'unread', 'email_label', 'email_placeholder', 'email_hint', 'email_save',
        'email_saved', 'reply_time_notice', 'reply_time_notice_no_email', 'privacy_note',
        'privacy_link', 'error_generic', 'retry', 'quick_replies_label', 'closed_notice',
        'mailed',
    ];

    /**
     * @param  string|null  $echoScript  URL of a module script that sets `window.Echo`; the
     *                                   widget loads it once there is a conversation to follow.
     *                                   Falls back to `support-chat.broadcast.script`.
     * @param  array<int, string>|null  $stylesheets  URLs of host stylesheets loaded inside the
     *                                                widget after its own, to restyle it. Added
     *                                                after `support-chat.stylesheets`.
     */
    public function __construct(
        public readonly ?string $echoScript = null,
        public readonly ?array $stylesheets = null,
    ) {}

    public function shouldRender(): bool
    {
        return SupportChat::active()
            && SupportChat::assetHash('js') !== null
            && SupportChat::assetHash('css') !== null
            // A deferred widget that starts on a hidden page is not mounted at all; one
            // that navigates onto a hidden page is hidden by its boot answer.
            && self::visibleOn(request());
    }

    /** False on pages listed under `support-chat.hidden` (route-name or path patterns). */
    public static function visibleOn(Request $page): bool
    {
        $hidden = (array) config('support-chat.hidden', []);
        $routes = (array) ($hidden['routes'] ?? []);
        $paths = (array) ($hidden['paths'] ?? []);

        return ($routes === [] && $paths === []) || ! PageMatcher::matches($page, $routes, $paths);
    }

    public function render(): View
    {
        $request = request();

        return view('support-chat::widget', [
            'config' => $this->payload($request),
            'scriptUrl' => SupportChat::assetUrl('js'),
            'stylesheetUrl' => SupportChat::assetUrl('css'),
            'style' => $this->style(),
        ]);
    }

    /** @return array<string, mixed> */
    public function payload(Request $request): array
    {
        if (SupportChat::deferred()) {
            return [...$this->staticPayload(), 'deferred' => true];
        }

        $static = $this->staticPayload();
        $visitor = $this->visitorPayload($request, $request);
        $visitor['proactive'] = [...$static['proactive'], ...$visitor['proactive']];

        return [...$static, ...$visitor];
    }

    /**
     * What depends on the visitor and the page they are on. `$request` carries the
     * visitor (session, cookies); `$page` is the page, which for a deferred boot
     * is rebuilt from the URL the widget reports.
     *
     * @return array<string, mixed>
     */
    public function visitorPayload(Request $request, Request $page): array
    {
        $context = app(ContextProvider::class)->resolve($request, $page->fullUrl());
        $conversation = app(ResolveConversation::class)->execute($request, $context);

        return [
            'csrf' => csrf_token(),
            'availability' => SupportChat::availability()->value,
            'identified' => $context->identified(),
            'has_conversation' => $conversation !== null,
            'unread' => $conversation?->unreadCount() ?? 0,
            'position' => $this->position($page),
            'proactive' => ['triggers' => $this->triggers($page, $context)],
            'open' => $page->query('support-chat') === 'open',
            'visible' => self::visibleOn($page),
        ];
    }

    /**
     * The same for every visitor on every page.
     *
     * @return array<string, mixed>
     */
    private function staticPayload(): array
    {
        $copy = array_intersect_key(SupportChat::copy(), array_flip(self::COPY_KEYS));

        return [
            'endpoints' => [
                'boot' => route('support-chat.boot'),
                'conversation' => route('support-chat.conversation'),
                'messages' => route('support-chat.messages.store'),
                'read' => route('support-chat.read'),
                'email' => route('support-chat.email'),
                'proactive' => route('support-chat.proactive'),
            ],
            'stylesheet' => SupportChat::assetUrl('css'),
            'stylesheets' => $this->hostStylesheets(),
            'agent' => [
                'name' => (string) (config('support-chat.agent.name') ?? ''),
                'role' => (string) (config('support-chat.agent.role') ?? ''),
                'avatar' => (string) (config('support-chat.agent.avatar') ?? ''),
            ],
            'copy' => (object) $copy,
            'quick_replies' => array_values(array_filter((array) config('support-chat.quick_replies', []), is_string(...))),
            'privacy_url' => (string) (config('support-chat.privacy_url') ?? ''),
            'limits' => ['message_length' => (int) config('support-chat.limits.message_length', 2000)],
            'timing' => [
                'reply_window_seconds' => (int) config('support-chat.live.reply_window_seconds', 300),
                'poll_seconds' => (int) config('support-chat.timing.poll_seconds', 4),
                'poll_idle_seconds' => (int) config('support-chat.timing.poll_idle_seconds', 20),
                'poll_max_seconds' => (int) config('support-chat.timing.poll_max_seconds', 60),
                'presence_seconds' => (int) config('support-chat.live.presence_seconds', 45),
            ],
            'broadcast' => [
                'enabled' => (bool) config('support-chat.broadcast.enabled'),
                'channel_prefix' => (string) config('support-chat.broadcast.channel_prefix', 'support-chat.'),
                'script' => (string) ($this->echoScript ?: config('support-chat.broadcast.script') ?: ''),
            ],
            'proactive' => [
                'session_max' => (int) config('support-chat.proactive.session_max', 1),
                'cooldown_hours' => (int) config('support-chat.proactive.cooldown_hours', 24),
                'dismiss_days' => (int) config('support-chat.proactive.dismiss_days', 30),
            ],
        ];
    }

    /** @return array<int, string> */
    private function hostStylesheets(): array
    {
        return collect([...(array) config('support-chat.stylesheets', []), ...($this->stylesheets ?? [])])
            ->filter(fn ($url) => is_string($url) && $url !== '')
            ->unique()
            ->values()
            ->all();
    }

    /** @return array{side: int, bottom: int, bottom_mobile: int, avoid: array<int, string>} */
    private function position(Request $request): array
    {
        $position = (array) config('support-chat.position', []);

        foreach ((array) ($position['pages'] ?? []) as $page) {
            if (is_array($page) && PageMatcher::matches($request, (array) ($page['routes'] ?? []), (array) ($page['paths'] ?? []))) {
                $position = array_merge($position, $page);
                break;
            }
        }

        return [
            'side' => (int) ($position['side'] ?? 20),
            'bottom' => (int) ($position['bottom'] ?? 20),
            'bottom_mobile' => (int) ($position['bottom_mobile'] ?? 16),
            'avoid' => array_values(array_filter((array) ($position['avoid'] ?? []), is_string(...))),
        ];
    }

    /** @return array<int, array{key: string, after_seconds: int|null, idle_seconds: int|null, audience: string, message: string}> */
    private function triggers(Request $request, VisitorContext $context): array
    {
        $triggers = collect((array) config('support-chat.proactive.triggers', []))
            ->filter(fn ($trigger) => is_array($trigger) && filled($trigger['key'] ?? null) && filled($trigger['message'] ?? null))
            ->filter(fn (array $trigger) => match ($trigger['audience'] ?? 'all') {
                'guest' => ! $context->identified(),
                'auth' => $context->identified(),
                default => true,
            })
            ->filter(fn (array $trigger) => PageMatcher::matches($request, (array) ($trigger['routes'] ?? []), (array) ($trigger['paths'] ?? [])));

        if ($context->identified() && $triggers->isNotEmpty()) {
            $states = ProactiveState::query()
                ->where('user_id', $context->userId)
                ->whereIn('trigger_key', $triggers->pluck('key'))
                ->get()
                ->keyBy('trigger_key');

            $dismissDays = (int) config('support-chat.proactive.dismiss_days', 30);
            $cooldownHours = (int) config('support-chat.proactive.cooldown_hours', 24);
            $maxShows = (int) config('support-chat.proactive.max_shows', 3);

            // Showing any teaser starts the cooldown for every trigger, not only this page's.
            $coolingDown = ProactiveState::query()
                ->where('user_id', $context->userId)
                ->where('last_shown_at', '>', now()->subHours($cooldownHours))
                ->exists();

            if ($coolingDown) {
                return [];
            }

            $triggers = $triggers->reject(function (array $trigger) use ($states, $dismissDays, $maxShows): bool {
                $state = $states->get($trigger['key']);

                return $state !== null && (
                    $state->dismissed_at?->gt(now()->subDays($dismissDays))
                    || ($maxShows > 0 && $state->shown_count >= $maxShows)
                );
            });
        }

        return $triggers->map(fn (array $trigger) => [
            'key' => (string) $trigger['key'],
            'after_seconds' => isset($trigger['after_seconds']) ? (int) $trigger['after_seconds'] : null,
            'idle_seconds' => isset($trigger['idle_seconds']) ? (int) $trigger['idle_seconds'] : null,
            'audience' => (string) ($trigger['audience'] ?? 'all'),
            'message' => (string) $trigger['message'],
        ])->values()->all();
    }

    private function style(): string
    {
        return collect((array) config('support-chat.theme', []))
            ->filter(fn ($value, $name) => is_string($name) && preg_match('/^[a-z0-9-]+$/i', $name) && (is_string($value) || is_int($value) || is_float($value)))
            ->map(fn ($value, string $name) => "--sc-{$name}: ".str_replace([';', '{', '}'], '', (string) $value))
            ->implode('; ');
    }
}
