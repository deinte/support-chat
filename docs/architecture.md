# Support Chat — architecture and contract

This document is the contract between the parts of the package (backend, widget) and the
host application. Keep it accurate: when the code deviates, update this file in the same
change.

## Goals and boundaries

- A self-contained Laravel package (`deinte/support-chat`, namespace `Deinte\SupportChat`)
  that lives in `packages/support-chat` and is required by the host through a Composer
  path repository. Moving the directory to its own repository must be all it takes to
  publish it.
- The package never references the host: no `App\` classes, no host models, no host
  route names, no product name, no person's name, no plan names, no Dutch marketing copy.
  Everything host-specific arrives through config and contracts.
- No build step. The widget is plain ES2020 and plain CSS, served by a package route. The
  host's Vite entry, Tailwind and Alpine are not involved.
- The feature is **off by default**. Off or half-configured means: no widget markup, no
  widget assets, every package route answers 404.

## Directory layout

```
packages/support-chat/
  composer.json
  README.md                        setup, config keys, Slack manifest, trigger schema
  docs/architecture.md             this file
  config/support-chat.php
  database/migrations/
  lang/{en,nl}/support-chat.php    generic UI chrome only (send, close, errors)
  resources/views/                 widget.blade.php, continue-expired.blade.php, mail/reply.blade.php
  resources/js/widget.js
  resources/css/widget.css
  routes/web.php                   widget API, assets, continue link (web middleware)
  routes/webhooks.php              Slack events (no web middleware, signature-verified)
  src/
    SupportChatServiceProvider.php
    SupportChat.php                enabled() / configured() / active(), copy(), asset URLs
    Contracts/                     ContextProvider, Availability, ReplyNotifier,
                                   InboundEmailDriver, SlackClient
    Data/                          VisitorContext, SlackMessageRef, InboundEmail
    Enums/                         ConversationStatus, MessageAuthor, AvailabilityStatus, ReplyMode
    Models/                        Conversation, Message, ProactiveState
    Actions/                       one class per use case (start, append, receive reply, ...)
    Slack/                         HttpSlackClient, VerifySlackSignature, ThreadFormatter, Mrkdwn
    Availability/                  ScheduleAvailability, SlackPresenceAvailability
    Http/Controllers, Http/Middleware, Http/Requests
    Jobs/                          ProcessSlackEvent, SendReplyFallback
    Mail/                          StaffReplyMail, MailReplyNotifier
    Inbound/                       NullInboundEmailDriver, HandleInboundEmail
    Console/                       PruneConversations
    Testing/                       FakeSlackClient, FakeContextProvider (shipped for host tests)
  tests/
```

## Contracts the host implements or overrides

All are bound in the container by the service provider from config class names, so the
host swaps them in `config/support-chat.php` without touching the package.

| Contract | Default | Purpose |
| --- | --- | --- |
| `Contracts\ContextProvider` | `Support\NullContextProvider` (everyone anonymous) | Who is this visitor and what should staff know |
| `Contracts\Availability` | `Availability\ScheduleAvailability` | online / away / unknown |
| `Contracts\ReplyNotifier` | `Mail\MailReplyNotifier` | Deliver a staff reply to an absent visitor |
| `Contracts\InboundEmailDriver` | `Inbound\NullInboundEmailDriver` | Parse an inbound-mail webhook into `Data\InboundEmail` |
| `Contracts\SlackClient` | `Slack\HttpSlackClient` | Slack Web API calls |

```php
interface ContextProvider
{
    /** $pageUrl is the page the visitor is on (the widget sends it; null when unknown). */
    public function resolve(Request $request, ?string $pageUrl = null): VisitorContext;
}

final readonly class VisitorContext
{
    public function __construct(
        public ?string $userId = null,      // host user key as a string; null = anonymous
        public ?string $name = null,
        public ?string $email = null,
        /** @var array<string, string> ordered label => value pairs shown to staff (e.g. event, plan, payment) */
        public array $facts = [],
        public ?string $adminUrl = null,    // staff deep link, shown in Slack only
    ) {}
}

interface Availability
{
    public function status(): AvailabilityStatus;   // Online | Away | Unknown
}

interface ReplyNotifier
{
    /** @param Collection<int, Message> $messages unread staff messages, oldest first */
    public function notify(Conversation $conversation, Collection $messages, string $continueUrl): void;
}

interface SlackClient
{
    /** @throws SlackException */
    public function postMessage(string $channel, string $text, array $blocks = [], ?string $threadTs = null): SlackMessageRef;
    /** @throws SlackException  'active' | 'away' */
    public function presence(string $userId): string;
}

interface InboundEmailDriver
{
    public function parse(Request $request): ?InboundEmail;   // null = not a valid inbound mail
}
```

`facts` values and `adminUrl` go to Slack only. They never reach the browser.

## Data model

Table names are prefixed `support_chat_`.

`support_chat_conversations`

| Column | Notes |
| --- | --- |
| `id` | bigint |
| `public_id` | ULID, unique. The only id the browser, the signed link and the broadcast channel ever see |
| `visitor_token` | 64 random chars, unique. Value of the visitor cookie |
| `user_id` | nullable string, indexed. `VisitorContext::userId` |
| `name`, `email` | nullable |
| `status` | `open` (waiting for staff), `waiting` (staff answered, waiting for visitor), `closed` |
| `slack_channel`, `slack_thread_ts` | nullable until the thread exists; unique together |
| `context` | JSON snapshot for staff: page URL, facts, admin URL, user agent family. No IP address |
| `last_seen_at` | touched by every widget poll |
| `visitor_last_read_at` | set when the panel shows the messages |
| `last_visitor_message_at`, `last_staff_message_at` | nullable |
| `closed_at` | nullable |
| timestamps | |

`support_chat_messages`

| Column | Notes |
| --- | --- |
| `id` | bigint |
| `conversation_id` | FK, cascade on delete |
| `author` | `visitor`, `staff`, `system` |
| `body` | plain text, max `limits.message_length` |
| `slack_ts` | nullable, unique with `conversation_id` (dedupes Slack retries) |
| `notified_at` | nullable; set when the message went out in a fallback mail |
| timestamps | |

`support_chat_proactive_states` (server-side cap for identified users)

| Column | Notes |
| --- | --- |
| `user_id`, `trigger_key` | unique together |
| `shown_count`, `last_shown_at`, `dismissed_at` | |

## Visitor identity

- Identified visitor: `VisitorContext::userId` is set. Their current conversation is the
  latest non-closed one with that `user_id`.
- Anonymous visitor: an encrypted, HttpOnly, SameSite=Lax cookie (`support_chat_visitor`,
  lifetime `retention.days`) holding `visitor_token`. It is set **only when the visitor
  sends a first message** (or opens a valid continue link), never on page load.
- When an identified visitor has no conversation by `user_id` but the cookie points to an
  anonymous one, that conversation is claimed (its `user_id`, `name`, `email` are filled).
- A closed conversation is never reopened. The next visitor message starts a new
  conversation and a new Slack thread.

## HTTP surface

Prefix `routes.prefix` (default `support-chat`), optional `routes.domain`, route names
`support-chat.*`. Everything is behind `EnsureSupportChatActive`, which answers 404 when
the feature is off or Slack is not configured.

Widget routes (`web` middleware, CSRF as usual, JSON in and out):

| Method and path | Name | Behaviour |
| --- | --- | --- |
| `GET {prefix}/conversation?after={messageId}` | `conversation` | Current conversation and its messages (only those after `after` when given). Touches `last_seen_at` |
| `POST {prefix}/messages` | `messages.store` | Send a visitor message. Starts the conversation and the Slack thread on the first one |
| `POST {prefix}/read` | `read` | Sets `visitor_last_read_at` to now. 204 |
| `POST {prefix}/email` | `email` | `{email}`: stores the address on the current conversation |
| `POST {prefix}/proactive` | `proactive` | `{key, action}` with action `shown`, `dismissed` or `accepted`. Persists only for identified users. 204 |
| `GET {prefix}/continue/{conversation:public_id}` | `continue` | Signed. Sets the visitor cookie, redirects to `continue.redirect_to` with `?support-chat=open` |
| `GET {prefix}/assets/{file}` | `asset` | `widget.{hash}.js` and `widget.{hash}.css`, immutable cache headers |

Webhook routes (no `web` group, so no session and no CSRF; throttled):

| Method and path | Name | Behaviour |
| --- | --- | --- |
| `POST {prefix}/slack/events` | `slack.events` | Slack Events API. Signature-verified |
| `POST {prefix}/inbound/email` | `inbound.email` | Hands the request to the `InboundEmailDriver`. 404 with the null driver |

### `GET conversation` response

```json
{
  "conversation": {
    "id": "01J...",
    "status": "open",
    "email_known": true,
    "awaiting_reply_since": "2026-11-29T22:00:00Z"
  },
  "messages": [
    { "id": 12, "author": "visitor", "body": "Hallo", "created_at": "2026-11-29T22:00:00Z" }
  ],
  "unread": 0,
  "availability": "online",
  "server_time": "2026-11-29T22:00:05Z"
}
```

`conversation` is `null` (and `messages` empty) when the visitor has none.
`awaiting_reply_since` is the time of the oldest visitor message that has no later staff
reply, else `null`. `unread` counts staff messages newer than `visitor_last_read_at`.
`email_known` never exposes the address itself.

### `POST messages` request and responses

Request: `{ "body": string, "email"?: string, "page_url"?: string, "website"?: string }`.
`website` is the honeypot.

| Status | Body | When |
| --- | --- | --- |
| 201 | `{conversation, message}` (same shapes as above) | Stored and delivered to Slack |
| 200 | `{conversation, message}` | Identical body repeated within `limits.duplicate_seconds`: returns the earlier message, stores nothing |
| 201 | `{conversation: null, message: {id: 0, ...}}` | Honeypot filled: pretends success, stores and sends nothing |
| 422 | `{message, errors}` | Validation |
| 429 | `{message}` | Rate limited |
| 502 | `{message, fallback_email}` | Slack rejected or timed out. Nothing is kept: the message (and a conversation created for it) is removed |

All error `message` values come from the package lang files (overridable through
`copy.*`), never from an exception.

## Slack bridge

Outgoing:

- First visitor message: `chat.postMessage` to `slack.channel`. The thread starter carries
  the staff context (name and email or "anonymous visitor" plus the first 8 characters of
  `public_id`, page URL, facts, admin link) and the message. `ts` becomes `slack_thread_ts`.
- Later visitor messages: `chat.postMessage` with `thread_ts`.
- Visitor text is sent as `plain_text` block elements and Slack-escaped (`&`, `<`, `>`) in
  the `text` fallback, so it can neither format nor mention.
- Posting happens inside the request with a short timeout (`slack.timeout`), so the
  visitor learns about a failure immediately.
- Logs carry the Slack error code and the conversation `public_id`. Never the token, never
  a message body.

Incoming (`POST slack/events`):

- `VerifySlackSignature`: HMAC-SHA256 over `v0:{timestamp}:{raw body}` with the signing
  secret, constant-time compare, timestamps older than 5 minutes rejected. Failure is 403
  with an empty body.
- `url_verification` returns the challenge.
- `event_callback` is acknowledged with 200 straight away and handed to the queued
  `ProcessSlackEvent` job.
- A message event becomes a staff reply only when all of these hold: `type` is `message`;
  `subtype` is absent, `file_share` or `thread_broadcast`; it has no `bot_id` and its
  `user` is not the bot itself; `channel` and `thread_ts` match a conversation; `ts`
  differs from `thread_ts`; the text is not empty. Everything else is ignored: edits
  (`message_changed`), deletions, joins, `bot_message`, messages outside a thread.
- Slack mrkdwn is flattened to plain text before storing (`<url|label>` becomes
  `label (url)`, user and channel mentions are reduced to their label, entities decoded).
- A reply that is exactly `slack.close_command` (default `!close`) closes the conversation
  instead of being stored as a message.
- `(conversation_id, slack_ts)` is unique, so Slack retries are harmless.

## Live chat versus email fallback

When a staff reply is stored (`Actions\ReceiveStaffReply`):

1. Status becomes `waiting`, `last_staff_message_at` is set.
2. If broadcasting is enabled, `Events\ConversationUpdated` is broadcast on the public
   channel `support-chat.{public_id}`. The payload is empty: it is a nudge that makes the
   widget fetch through its normal, cookie-protected endpoint. Without broadcasting the
   widget's poll picks the reply up.
3. `ReplyMode` is decided:
   - `Live` when the reply arrives within `live.reply_window_seconds` (default 300) of
     `last_visitor_message_at` **and** `last_seen_at` is within `live.presence_seconds`
     (default 45).
   - `Async` otherwise.
4. `SendReplyFallback` is queued with a delay: `fallback.delay_seconds` (default 60) for
   `Async`, `fallback.live_unread_seconds` (default 600, `null` disables) for `Live`.

`SendReplyFallback` collects the staff messages that are newer than
`visitor_last_read_at` and have no `notified_at`. It does nothing when that set is empty
(the visitor read them in the widget) or when the conversation has no usable email
address. Otherwise it calls the `ReplyNotifier` once with all of them and a temporary
signed `continue` URL (`continue.link_days`, default 7), then stamps `notified_at`.

So a live reply that the visitor reads never produces a mail, an async reply is mailed
after a short grace period, and several quick staff replies become one mail.

The widget shows `copy.reply_time_notice` once `awaiting_reply_since` is older than the
reply window. When no email is known it shows `copy.reply_time_notice_no_email` with an
inline email field instead.

## Availability

`AvailabilityStatus`: `Online`, `Away`, `Unknown`. `Unknown` renders no indicator at all.

- `availability.manual` (`SUPPORT_CHAT_AVAILABLE`): `true` or `false` forces the answer;
  unset means automatic.
- `ScheduleAvailability`: `availability.timezone` and `availability.hours` (per weekday a
  `[from, until]` pair or `null`). No hours configured means `Unknown`.
- `SlackPresenceAvailability`: `users.getPresence` for `availability.slack_user_ids`
  (needs the `users:read` bot scope), cached `availability.cache_seconds`. `active` for
  any listed user means `Online`. On any API error it falls back to the schedule.

## Widget

`<x-support-chat::widget />` renders nothing unless `SupportChat::active()`. When active
it outputs the stylesheet link, one root element, a JSON bootstrap script and the deferred
script tag.

Bootstrap payload (`<script type="application/json" data-support-chat-config>`):

```json
{
  "endpoints": { "conversation": "", "messages": "", "read": "", "email": "", "proactive": "" },
  "csrf": "",
  "agent": { "name": "", "role": "", "avatar": "" },
  "availability": "online",
  "identified": false,
  "has_conversation": false,
  "unread": 0,
  "copy": {},
  "quick_replies": [""],
  "privacy_url": "",
  "limits": { "message_length": 2000 },
  "timing": { "reply_window_seconds": 300, "poll_seconds": 4, "poll_idle_seconds": 20, "poll_max_seconds": 60 },
  "broadcast": { "enabled": false, "channel_prefix": "support-chat." },
  "position": { "side": 20, "bottom": 20, "bottom_mobile": 16, "avoid": [] },
  "proactive": { "session_max": 1, "cooldown_hours": 24, "dismiss_days": 30, "triggers": [] },
  "open": false
}
```

The server resolves everything page-specific before rendering: only the triggers and the
position offsets that match the current route or path are sent, and triggers an identified
user has dismissed or exhausted are left out. `open` is true when the URL carries
`?support-chat=open`.

Behaviour the widget must honour:

- Mobile first, usable from 320px. The panel is a bottom sheet on small screens and a
  floating card on larger ones. `env(safe-area-inset-*)` is respected. Nothing the widget
  renders may create horizontal overflow.
- Bubble position: `position.bottom` / `bottom_mobile` (already resolved for this page)
  plus the measured height of any visible element matching an `avoid` selector that
  overlaps the bubble's corner, so fixed bottom bars are never covered.
- Dialog semantics: `role="dialog"`, labelled, focus moves into the panel on open, Tab is
  trapped, Escape closes, focus returns to the bubble. `aria-live="polite"` on the message
  list. `prefers-reduced-motion` disables transitions.
- All message text is inserted with `textContent`. `http(s)` URLs are linkified by
  building anchor elements, never by `innerHTML`.
- Polling: `poll_seconds` while the panel is open and a reply is awaited, backing off to
  `poll_idle_seconds` and at most `poll_max_seconds`; paused while the tab is hidden;
  resumes on visibility. With `broadcast.enabled` and a global `window.Echo`, it listens
  on `channel_prefix + conversation.id` and fetches on every event, and keeps a slow poll
  as a safety net.
- Survives Livewire `wire:navigate` page swaps: it re-mounts when its root element is
  replaced and never double-initialises.
- Public API: `window.SupportChat.open()`, `.close()`, `.toggle()`, `.send(text)`. Any
  element with `data-support-chat-open` opens the panel on click.

### Proactive triggers

Config schema (`proactive.triggers[]`):

| Key | Type | Meaning |
| --- | --- | --- |
| `key` | string | Stable id, used for dismiss memory and caps |
| `routes` | string[] | Route-name patterns (`Str::is`), e.g. `events.*` |
| `paths` | string[] | Path patterns (`Request::is`), e.g. `prijzen` |
| `after_seconds` | int or null | Fire this long after the visitor first reached a matching page in this tab session |
| `idle_seconds` | int or null | Fire after this long without pointer, key or scroll input on a matching page |
| `audience` | `all`, `guest`, `auth` | Who may see it |
| `message` | string | Teaser text |

A trigger fires when either timing condition is met. Rules enforced by the widget:

- Never while the panel is open, while the visitor has a conversation, while the tab is
  hidden, while a pointer is down, within 2 seconds of a click or form submit, or within
  5 seconds of typing in a form field. A blocked trigger waits and retries.
- At most one teaser on screen, at most `proactive.session_max` per tab session.
- Dismissing stores the key for `proactive.dismiss_days`; showing starts a
  `proactive.cooldown_hours` cooldown for every trigger (`localStorage`). For identified
  users the same is recorded server-side through `POST proactive` and applied when the
  bootstrap payload is built.
- Clicking the teaser opens the panel with the teaser text as the greeting.

## Abuse protection

- Honeypot field `website`.
- Rate limit `limits.per_minute` (default 6) and `limits.per_hour` (default 40) per
  visitor key (user id, else visitor token, else IP), plus a per-IP limit at twice those
  values.
- `limits.message_length` (default 2000). Bodies are trimmed and stripped of control
  characters; they are stored and rendered as plain text.
- Duplicate guard `limits.duplicate_seconds` (default 30).

## Retention

`support-chat:prune` deletes conversations (and their messages) whose last activity is
older than `retention.days` (default 365) and closes conversations idle for
`retention.auto_close_days` (default 30). The service provider schedules it daily when the
feature is active, so the host scheduler file is not touched.

## Testing approach

Package tests live in `packages/support-chat/tests` and run in the host's Pest run (the
directory is added to the host's Feature suite). They bind `Testing\FakeContextProvider`
and `Testing\FakeSlackClient`, never a host class, and an architecture test asserts that
nothing in `Deinte\SupportChat` uses the `App` namespace. On extraction the base test case
is swapped for Orchestra Testbench; nothing else changes.
