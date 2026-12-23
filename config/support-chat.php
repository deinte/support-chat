<?php

declare(strict_types=1);

use Deinte\SupportChat\Availability\ScheduleAvailability;
use Deinte\SupportChat\Inbound\NullInboundEmailDriver;
use Deinte\SupportChat\Mail\MailReplyNotifier;
use Deinte\SupportChat\Slack\HttpSlackClient;
use Deinte\SupportChat\Slack\SlackStaffNameResolver;
use Deinte\SupportChat\Support\NullContextProvider;

return [

    /*
    | Master switch. Off, or on without the three Slack values below, means: no
    | widget markup, no assets, and every package route answers 404.
    */
    'enabled' => (bool) env('SUPPORT_CHAT_ENABLED', false),

    /*
    | How the widget gets what depends on the visitor and the page (CSRF token,
    | unread count, availability, teasers, position):
    | - inline: in the markup. Simple, but the page must not be cached, and a
    |   single-page app keeps the first page's teasers after navigating.
    | - deferred: the markup is the same for everyone; the widget asks
    |   `{prefix}/boot` on load and after every client-side navigation
    |   (Inertia, popstate, or a `support-chat:navigate` event).
    */
    'boot' => env('SUPPORT_CHAT_BOOT', 'inline'),

    /*
    | Pages without the bubble: route-name patterns and path patterns, e.g.
    | ['routes' => ['admin.*'], 'paths' => ['checkout/*']].
    */
    'hidden' => [
        'routes' => [],
        'paths' => [],
    ],

    /*
    | Queue for the Slack event job, the reply fallback mail and broadcasts.
    | null uses the application's default queue.
    */
    'queue' => env('SUPPORT_CHAT_QUEUE'),

    'routes' => [
        'prefix' => env('SUPPORT_CHAT_PREFIX', 'support-chat'),
        // Restrict every package route to one host, e.g. the dashboard host.
        'domain' => env('SUPPORT_CHAT_DOMAIN'),
        // Middleware for the widget API, assets and the continue link.
        'middleware' => ['web'],
        // Throttle for the Slack and inbound-mail webhooks, per IP, per minute.
        'webhook_per_minute' => 600,
    ],

    'slack' => [
        'bot_token' => env('SLACK_SUPPORT_BOT_TOKEN'),
        'signing_secret' => env('SLACK_SUPPORT_SIGNING_SECRET'),
        'channel' => env('SLACK_SUPPORT_CHANNEL'),
        // Seconds the visitor's request waits for Slack before answering 502.
        'timeout' => (int) env('SLACK_SUPPORT_TIMEOUT', 5),
        // A thread reply that is exactly this closes the conversation.
        'close_command' => '!close',
        // The bot's own user id. Optional: it is also read from each event's
        // `authorizations`, so the bot never answers itself either way.
        'bot_user_id' => env('SLACK_SUPPORT_BOT_USER_ID'),
        // Names stored with each staff reply, by Slack user id, e.g.
        // ['U0123ABCD' => 'Sam']. Others are asked from Slack's users.info
        // (needs the users:read bot scope) and cached this many seconds.
        'staff_names' => [],
        // Profile pictures stored with each staff reply, by Slack user id; others
        // come from users.info (image_72), like the names.
        'staff_avatars' => [],
        'staff_name_cache_seconds' => 86400,
        // Visitor messages are posted under the visitor's name, so the thread
        // shows who said what (needs chat:write.customize). Their icon is a
        // picture with their initials (from the name, else the email), served
        // by this app over https; anonymous visitors get the emoji instead.
        'visitor_avatars' => true,
        'visitor_icon' => ':bust_in_silhouette:',
        // Reactions on staff replies showing what reached the visitor: read in
        // the chat, or mailed because they had left (needs reactions:write).
        // Set one to null to leave it out.
        'receipts' => [
            'seen' => 'eyes',
            'mailed' => 'email',
        ],
        // Reaction on the thread's first message while the visitor is on the
        // site (their widget checked in lately), so the channel shows who is
        // still around (needs reactions:write). null leaves it out.
        'presence' => 'large_green_circle',
    ],

    /*
    | Implementations of the package contracts. Swap any of them for your own.
    */
    'contracts' => [
        'context_provider' => NullContextProvider::class,
        'availability' => ScheduleAvailability::class,
        'reply_notifier' => MailReplyNotifier::class,
        'inbound_email_driver' => NullInboundEmailDriver::class,
        'slack_client' => HttpSlackClient::class,
        'staff_name_resolver' => SlackStaffNameResolver::class,
    ],

    /*
    | A staff reply counts as live chat when it arrives within the reply window
    | of the visitor's last message and the visitor's widget polled within
    | presence_seconds. Otherwise it is mailed.
    */
    'live' => [
        'reply_window_seconds' => (int) env('SUPPORT_CHAT_REPLY_WINDOW', 300),
        'presence_seconds' => (int) env('SUPPORT_CHAT_PRESENCE_SECONDS', 45),
    ],

    /*
    | Shown to the visitor (as a mailto link) when Slack cannot be reached.
    */
    'fallback_email' => env('SUPPORT_CHAT_FALLBACK_EMAIL'),

    'fallback' => [
        // Grace period before an async reply is mailed.
        'delay_seconds' => (int) env('SUPPORT_CHAT_FALLBACK_DELAY', 60),
        // Unread replies are mailed once the visitor is gone (no widget heartbeat
        // within live.presence_seconds). While they stay on the site, a reply still
        // unread after this long is mailed anyway. null: never while they stay.
        'live_unread_seconds' => 600,
        // Optional Reply-To address for the fallback mail (see inbound email);
        // {conversation} is replaced by the conversation's public id.
        'reply_to' => env('SUPPORT_CHAT_REPLY_TO'),
        // Mailer to send with; null uses the default mailer.
        'mailer' => null,
    ],

    'continue' => [
        // How long the "continue the chat" link in the fallback mail stays valid.
        'link_days' => 7,
        // Where the continue link lands; ?support-chat=open is appended.
        'redirect_to' => env('SUPPORT_CHAT_CONTINUE_URL', '/'),
    ],

    'availability' => [
        // true or false forces online / away; null decides automatically.
        // Unset or empty (SUPPORT_CHAT_AVAILABLE=) both mean automatic.
        'manual' => in_array($available = env('SUPPORT_CHAT_AVAILABLE'), [null, ''], true) ? null : (bool) $available,
        'timezone' => env('SUPPORT_CHAT_TIMEZONE', env('APP_TIMEZONE', 'UTC')),
        // Either a string such as "mon-fri 09:00-17:30; sat 10:00-12:00" or an
        // array keyed mon..sun with a [from, until] pair or null. Empty: unknown.
        'hours' => env('SUPPORT_CHAT_HOURS'),
        // SlackPresenceAvailability (needs users:read) watches the Slack users who
        // answered a chat in the last detect_days days. Listing user ids here
        // (U0123ABCD,U0456EFGH) overrides that; normally leave it empty.
        'slack_user_ids' => array_values(array_filter(explode(',', (string) env('SUPPORT_CHAT_SLACK_USER_IDS', '')))),
        'detect_days' => 30,
        'cache_seconds' => 60,
    ],

    'broadcast' => [
        // Needs a configured broadcaster and Laravel Echo: either on the page as
        // window.Echo, or a module script that sets it, loaded only once a visitor
        // has a conversation (or pass `echo-script` to the widget component).
        'enabled' => (bool) env('SUPPORT_CHAT_BROADCAST', false),
        'channel_prefix' => 'support-chat.',
        'script' => env('SUPPORT_CHAT_ECHO_SCRIPT'),
    ],

    'limits' => [
        'message_length' => 2000,
        'per_minute' => 6,
        'per_hour' => 40,
        'duplicate_seconds' => 30,
        // New conversations (each one opens a Slack thread) per IP per hour.
        'conversations_per_hour' => 10,
    ],

    'retention' => [
        'days' => (int) env('SUPPORT_CHAT_RETENTION_DAYS', 365),
        'auto_close_days' => (int) env('SUPPORT_CHAT_AUTO_CLOSE_DAYS', 30),
    ],

    'timing' => [
        'poll_seconds' => (int) env('SUPPORT_CHAT_POLL_SECONDS', 4),
        'poll_idle_seconds' => 20,
        'poll_max_seconds' => 60,
    ],

    // Who the visitor talks to, shown in the widget header.
    'agent' => [
        'name' => null,
        'role' => null,
        'avatar' => null,
    ],

    /*
    | Override any widget string (see lang/en/support-chat.php, "widget" and
    | "errors"), e.g. ['greeting' => 'Hi! How can we help?'].
    */
    'copy' => [],

    'quick_replies' => [],

    'privacy_url' => null,

    /*
    | Bubble position in pixels. `pages` overrides the defaults where `routes`
    | (route-name patterns) or `paths` (path patterns) match, e.g.
    | ['routes' => ['checkout.*'], 'bottom' => 96, 'avoid' => ['.sticky-cta']].
    | The bubble lifts above fixed or sticky elements matching `avoid`, above
    | any element marked `data-support-chat-avoid` (mark only bars that stay
    | put, or the bubble moves along while the page scrolls), and above any
    | match or button or field the visitor cannot scroll out of its corner,
    | such as the last button on a page.
    */
    'position' => [
        'side' => 20,
        'bottom' => 20,
        'bottom_mobile' => 16,
        'avoid' => [],
        'pages' => [],
    ],

    /*
    | Proactive teasers. Each trigger: key, routes, paths, after_seconds,
    | idle_seconds, audience (all|guest|auth), message.
    */
    'proactive' => [
        'session_max' => 1,
        'cooldown_hours' => 24,
        'dismiss_days' => 30,
        // An identified user is not shown the same trigger more often than this.
        'max_shows' => 3,
        'triggers' => [],
    ],

    /*
    | CSS custom properties on the widget root: ['accent' => '#123456'] becomes
    | --sc-accent: #123456.
    */
    'theme' => [],

    /*
    | URLs of your own stylesheets, loaded inside the widget's shadow root after
    | its own CSS, for anything the theme variables cannot do. The widget tag
    | takes more: <x-support-chat::widget :stylesheets="[...]" />.
    */
    'stylesheets' => [],

];
