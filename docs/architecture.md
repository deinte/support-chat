# Support Chat — architecture and contract

This document is the contract between the parts of the package (backend, widget) and the
host application. Keep it accurate: when the code deviates, update this file in the same
change.

## Goals and boundaries

- A self-contained Laravel package (`deinte/support-chat`, namespace `Deinte\SupportChat`)
  in its own repository (github.com/deinte/support-chat), required by each host app
  through a Composer `vcs` repository. Several apps run it, so a change lands in the
  package once and reaches every host with a version bump.
- The package never references the host: no `App\` classes, no host models, no host
  route names, no product name, no person's name, no plan names, no Dutch marketing copy.
  Everything host-specific arrives through config and contracts.
- No build step. The widget is plain ES2020 and plain CSS, served by a package route. The
  host's Vite entry, Tailwind and Alpine are not involved.
- The feature is **off by default**. Off or half-configured means: no widget markup, no
  widget assets, every package route answers 404.

## Directory layout

```
support-chat/
  composer.json
  README.md                        setup, config keys, Slack manifest, trigger schema
  docs/architecture.md             this file
  config/support-chat.php
  database/migrations/
  resources/lang/{en,nl}/support-chat.php  neutral strings: widget copy keys, API errors, Slack labels, fallback mail, expired page
  resources/views/                 widget.blade.php, continue-expired.blade.php, mail/reply.blade.php
  resources/js/widget.js
  resources/css/widget.css
  dev/                             static demo pages + dependency-free Node mock of the widget API (not shipped)
  routes/web.php                   widget API, assets, continue link (web middleware)
  routes/webhooks.php              Slack events (no web middleware, signature-verified)
  src/
    SupportChatServiceProvider.php
    SupportChat.php                enabled() / configured() / active(), copy(), asset URLs
    Contracts/                     ContextProvider, Availability, ReplyNotifier,
                                   InboundEmailDriver, SlackClient, StaffNameResolver
    Data/                          VisitorContext, SlackMessageRef, InboundEmail
    Enums/                         ConversationStatus, MessageAuthor, AvailabilityStatus, ReplyMode
    Models/                        Conversation, Message, ProactiveState
    Actions/                       one class per use case (start, append, receive reply, ...)
    Slack/                         SlackConnector (Saloon) with Resources/, Requests/{Chat,Users}/,
                                   Data/; HttpSlackClient, SlackStaffNameResolver,
                                   VerifySlackSignature, ThreadFormatter, Mrkdwn
    Availability/                  ScheduleAvailability, SlackPresenceAvailability
    Http/Controllers, Http/Middleware, Http/Requests
    Jobs/                          ProcessSlackEvent, SendReplyFallback
    Mail/                          StaffReplyMail, MailReplyNotifier
    Inbound/                       NullInboundEmailDriver, HandleInboundEmail
    Console/                       PruneConversations
    Testing/                       FakeSlackClient, FakeContextProvider (shipped for host tests)
    Support/                       NullContextProvider, rate limiter, cookie, page matching, body cleaning
    Events/                        ConversationUpdated (broadcast nudge)
    Exceptions/                    SlackException (carries Slack's error code only)
    View/Components/               Widget (`<x-support-chat::widget />`)
  tests/
```

## Contracts the host implements or overrides

All are bound in the container by the service provider from config class names, so the
host swaps them in `config/support-chat.php` without touching the package.

| Contract | Default | Purpose |
| --- | --- | --- |
| `Contracts\ContextProvider` | `Support\NullContextProvider` (everyone anonymous) | Who is this visitor and what should staff know |
| `Contracts\Availability` | `Availability\ScheduleAvailability` | online / reachable / away / unknown |
| `Contracts\ReplyNotifier` | `Mail\MailReplyNotifier` | Deliver a staff reply to an absent visitor |
| `Contracts\InboundEmailDriver` | `Inbound\NullInboundEmailDriver` | Parse an inbound-mail webhook into `Data\InboundEmail` |
| `Contracts\SlackClient` | `Slack\HttpSlackClient` | Slack Web API calls, through the Saloon `Slack\SlackConnector` |
| `Contracts\StaffNameResolver` | `Slack\SlackStaffNameResolver` | Name of the Slack user who wrote a staff reply |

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
    /** @throws SlackException  $as posts under another name and icon (needs chat:write.customize) */
    public function postMessage(string $channel, string $text, array $blocks = [], ?string $threadTs = null, ?SlackIdentity $as = null): SlackMessageRef;
    /** @throws SlackException  needs reactions:write; already_reacted is not an error */
    public function addReaction(string $channel, string $timestamp, string $emoji): void;
    /** @throws SlackException  needs users:read */
    public function presence(string $userId): SlackPresence;
    /** @throws SlackException  name and https avatar from users.info (needs users:read) */
    public function userInfo(string $userId): SlackUser;
}

interface StaffNameResolver
{
    /** null when unknown; never throws, a reply is stored either way */
    public function name(string $slackUserId): ?string;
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
| `context` | JSON snapshot for staff: page URL, facts, admin URL, user agent family ("Safari on iOS", never the full string), and the locale the conversation started in (used for the fallback mail). No IP address |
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
| `slack_user_id` | nullable; the Slack user who wrote a staff reply |
| `author_name` | nullable; that user's name when the reply arrived (a snapshot, never updated) |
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
| `POST {prefix}/email` | `email` | `{email}`: stores the address on the current conversation. 200 `{conversation}`, 422 `{message, errors}` |
| `POST {prefix}/proactive` | `proactive` | `{key, action}` with action `shown`, `dismissed` or `accepted`. Persists only for identified users. 204 |
| `GET {prefix}/continue/{conversation}` | `continue` | Signed (`conversation` is the `public_id`). Sets the visitor cookie, redirects to `continue.redirect_to` with `?support-chat=open`. Expired, tampered, unsigned or unknown: the `continue-expired` page with status 403 (the same answer for all four, so the link reveals nothing), whose button leads to the same `continue.redirect_to` with `?support-chat=open`, so a visitor whose cookie or login is still there gets the chat reopened |
| `GET {prefix}/assets/{file}` | `asset` | `widget.{hash}.js` and `widget.{hash}.css`, immutable cache headers. Outside the `web` group, so the year-long cached response carries no session cookie. An outdated hash (a page rendered before a deploy) gets the current file with `no-cache`; any other name is 404 |

Webhook routes (no `web` group, so no session and no CSRF; throttled):

| Method and path | Name | Behaviour |
| --- | --- | --- |
| `POST {prefix}/slack/events` | `slack.events` | Slack Events API. Signature-verified |
| `POST {prefix}/inbound/email` | `inbound.email` | Hands the request to the `InboundEmailDriver`. 404 when it returns null (always with the null driver), 204 once handled, 502 when Slack fails (so the mail provider retries) |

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
  "server_time": "2026-11-29T22:00:05Z",
  "csrf": "..."
}
```

`conversation` is `null` (and `messages` empty) when the visitor has none.
`awaiting_reply_since` is the time of the oldest visitor message that has no later staff
reply, else `null`. `unread` counts staff messages newer than `visitor_last_read_at`.
`email_known` never exposes the address itself. `csrf` is the current CSRF token: after a
419 the widget fetches this endpoint, takes the fresh token and retries the send once.

When an address is stored for a conversation whose Slack thread already exists (through
`POST email` or the `email` field of a later message), a short notice with the address is
posted into the thread, best effort. Saving the same address again posts nothing.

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
`copy.*`), never from an exception. The same lookup (`SupportChat::text()`) serves every
string the package renders: widget copy, errors, Slack labels, the fallback mail and the
expired page, so a `copy` override reaches all of them.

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
  secret, constant-time compare, timestamps more than 5 minutes old (or ahead) rejected, the 300-second edge accepted. Failure is 403
  with an empty body.
- `url_verification` returns the challenge.
- `event_callback` is acknowledged with 200 straight away and handed to the queued
  `ProcessSlackEvent` job.
- A message event becomes a staff reply only when all of these hold: `type` is `message`;
  `subtype` is absent, `file_share` or `thread_broadcast`; it has no `bot_id` and its
  `user` is not the bot itself (the bot's ids come from the event's `authorizations`
  entries with `is_bot`, plus the optional `slack.bot_user_id`); `channel` and `thread_ts` match a conversation; `ts`
  differs from `thread_ts`; the text is not empty. Everything else is ignored: edits
  (`message_changed`), deletions, joins, `bot_message`, messages outside a thread.
- Slack mrkdwn is flattened to plain text before storing (`<url|label>` becomes
  `label (url)`, user and channel mentions are reduced to their label, entities decoded).
- A reply that is exactly `slack.close_command` (default `!close`) closes the conversation
  instead of being stored as a message.
- `(conversation_id, slack_ts)` is unique, so Slack retries are harmless.
- The event's `user` is stored as the reply's `slack_user_id`, and `Contracts\StaffNameResolver`
  gives its `author_name`. The default `Slack\SlackStaffNameResolver` uses
  `slack.staff_names` (Slack user id => name) first, then `users.info` (needs the
  `users:read` bot scope): the profile's first name, else the real name, cached
  `slack.staff_name_cache_seconds`. When Slack refuses (`missing_scope`, `user_not_found`)
  or does not answer within `slack.timeout`, the name stays empty, the refusal is cached
  for 5 minutes and logged with its error code and the user id only; the reply is stored
  and delivered as usual. The lookup runs after the retry check, so a retry asks nothing.
  The name is for the host's own views: the widget payload and the fallback mail do not
  carry it.

## Live chat versus email fallback

When a staff reply is stored (`Actions\ReceiveStaffReply`):

1. Status becomes `waiting`, `last_staff_message_at` is set. A reply in a closed
   conversation's thread is stored but leaves it closed. A repeated `ts` (a Slack retry)
   is ignored before any of the steps below.
2. If broadcasting is enabled, `Events\ConversationUpdated` is broadcast on the public
   channel `support-chat.{public_id}`. The payload is empty: it is a nudge that makes the
   widget fetch through its normal, cookie-protected endpoint. Without broadcasting the
   widget's poll picks the reply up.
3. `ReplyMode` is decided:
   - `Live` when the reply arrives within `live.reply_window_seconds` (default 300) of
     `last_visitor_message_at` **and** `last_seen_at` is within `live.presence_seconds`
     (default 45).
   - `Async` otherwise. Both bounds are inclusive (300 seconds is still live, 301 is not).
4. `SendReplyFallback` is queued with a delay: `fallback.delay_seconds` (default 60) for
   `Async`, `live.presence_seconds` (default 45) for `Live`. It is unique per
   conversation until it runs, so later replies do not queue their own.

`SendReplyFallback` collects the staff messages that are newer than
`visitor_last_read_at` and have no `notified_at`. It does nothing when that set is empty
(the visitor read them in the widget) or when the conversation has no usable email
address. While the visitor is still present (`last_seen_at` within
`live.presence_seconds`) and the oldest of those replies is younger than
`fallback.live_unread_seconds` (default 600), it queues itself again after
`live.presence_seconds` instead of mailing. With `live_unread_seconds` null it never
mails while the visitor is present. Otherwise it calls the `ReplyNotifier` once with
all of them and a temporary signed `continue` URL (`continue.link_days`, default 7,
signed for the host in `context.origin` when known), then stamps `notified_at`.

So a reply the visitor reads never produces a mail, a reply to a visitor who left is
mailed within a minute, and several quick staff replies become one mail.

The widget shows `copy.reply_time_notice` once `awaiting_reply_since` is older than the
reply window. When no email is known it shows `copy.reply_time_notice_no_email` with an
inline email field instead.

## Availability

`AvailabilityStatus`: `Online`, `Reachable`, `Away`, `Unknown`. `Unknown` renders no
indicator at all; `Reachable` (not at the screen, but notified and often back quickly)
renders a ring in the online colour.

- `availability.manual` (`SUPPORT_CHAT_AVAILABLE`): `true` or `false` forces the answer;
  unset or empty means automatic.
- `ScheduleAvailability`: `availability.timezone` and `availability.hours` (per weekday a
  `[from, until]` pair or `null`). No hours configured means `Unknown`.
- `SlackPresenceAvailability`: `users.getPresence` (needs the `users:read` bot scope) for
  the Slack users who answered a chat in the last `availability.detect_days` (30) days,
  at most ten, most recent first; `availability.slack_user_ids` overrides that list.
  With nobody known yet it answers with the schedule. Cached `availability.cache_seconds`. `active` for
  any listed user means `Online`, at any hour. When all of them are away the schedule
  decides: outside the opening hours `Away`, inside them (or without hours) `Reachable`,
  because a new chat still notifies their phone. On any API error it falls back to the
  schedule.

## Widget

`<x-support-chat::widget />` renders nothing unless `SupportChat::active()` (and both widget
files exist). When active
it outputs one root element, a JSON bootstrap script and the deferred script tag:

```html
<link rel="preload" as="style" href="{widget.{hash}.css}">          <!-- optional -->
<div data-support-chat style="--sc-primary: #4A1F3D; --sc-font: 'Outfit', sans-serif">
  <script type="application/json" data-support-chat-config>{...}</script>
</div>
<script src="{widget.{hash}.js}" defer></script>
```

The component does **not** output a page-level `<link rel="stylesheet">`: the widget renders
inside a shadow root (see "Isolation"), where page stylesheets do not apply, so it loads
the stylesheet itself from the payload's `stylesheet` URL. A `preload` hint is fine.

Bootstrap payload (`<script type="application/json" data-support-chat-config>`, inside
the root element):

```json
{
  "endpoints": { "conversation": "", "messages": "", "read": "", "email": "", "proactive": "" },
  "csrf": "",
  "stylesheet": "",
  "stylesheets": [""],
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
`?support-chat=open`; the widget removes that parameter with `history.replaceState`.
`stylesheet` is the hashed `asset` URL of `widget.{hash}.css`; `stylesheets` are the host's
own (config `stylesheets`, then the tag's `:stylesheets`), loaded after it inside the shadow
root so they can restyle the widget. A host stylesheet that fails to load is skipped. Before the first fetch the
widget trusts `has_conversation` and `unread` for the bubble badge; every `GET
conversation` response then replaces them (and `availability`). `server_time` gives the
widget its clock offset, so the reply-window check does not depend on the visitor's clock.

### Isolation

The widget attaches an open shadow root to `[data-support-chat]` and builds all of its DOM
there. Host CSS (Tailwind preflight, utilities, `[x-cloak]`, anything global) cannot select
into it and widget CSS cannot leak out; `:host { all: initial }` stops inherited text
styles. Custom properties do inherit through the boundary, which is exactly how theming
works. Strict class namespacing was rejected because preflight's element selectors
(`button`, `input`, `img`, `ol`) would still restyle the widget's elements.

### Theme variables

The host's `theme` config is rendered as `--sc-{name}` custom properties in the root
element's `style` attribute. Every name has a neutral default in `widget.css`; unknown
names are ignored.

| Variable | Controls | Default |
| --- | --- | --- |
| `--sc-font` | Font stack for everything | system UI stack |
| `--sc-text` | Primary text, staff bubble text | `#1f1f24` |
| `--sc-text-muted` | Role line, timestamps, hints, notices, privacy note (keep ≥ 4.5:1 on `canvas` and `surface`) | `#55555f` |
| `--sc-canvas` | Message area background, quiet hover backgrounds | `#f4f4f6` |
| `--sc-surface` | Panel, teaser, staff bubbles, fields, chips | `#ffffff` |
| `--sc-border` | Hairlines: panel and card borders, separators | 12% text |
| `--sc-border-strong` | Field and chip outlines, sheet grabber | 30% text |
| `--sc-primary` | Bubble, visitor bubbles, send and save buttons | `#1f1f24` |
| `--sc-primary-hover` | Hover of the above | `#3a3a42` |
| `--sc-on-primary` | Text and icons on `primary` | `#ffffff` |
| `--sc-accent` | Avatar fallback background, chip hover | `#e9e9ee` |
| `--sc-on-accent` | Text on `accent` | `#1f1f24` |
| `--sc-highlight` | Unread badge | `#c62828` |
| `--sc-on-highlight` | Badge text | `#ffffff` |
| `--sc-focus` | Focus ring (2px, offset 2px) | `#2557d6` |
| `--sc-online` / `--sc-away` | Availability dot | green / amber |
| `--sc-reachable` | Ring of the reachable dot | `--sc-online` |
| `--sc-error` | Failed-send icon, field errors | `#b3261e` |
| `--sc-radius` | Panel and teaser corners | `16px` |
| `--sc-radius-message` | Message bubble corners | `18px` |
| `--sc-radius-button` | Bubble, chips, buttons | `999px` |
| `--sc-radius-field` | Text fields | `12px` |
| `--sc-shadow` | The one floating shadow: bubble, teaser, desktop panel | soft two-layer |
| `--sc-scrim` | Backdrop behind the mobile sheet | 40% black |
| `--sc-z` | `z-index` of every widget layer | `1000` |
| `--sc-panel-width` | Desktop panel width | `380px` |
| `--sc-bubble-size` | Bubble height (keep ≥ 44px) | `56px` |

### Copy keys

The widget has no strings of its own. It reads these `copy` keys; a missing key renders
nothing (or drops the element), never a fallback text.

| Key | Where |
| --- | --- |
| `bubble_label` | Bubble text on wide screens and the bubble's accessible name |
| `greeting` | First staff-style message in the panel (a clicked teaser replaces it) |
| `online`, `reachable`, `away` | Availability label in the header and the bubble's accessible name |
| `close`, `dismiss`, `send` | Accessible names of the close, teaser-dismiss and send buttons |
| `placeholder` | Composer placeholder and accessible name |
| `you` | Screen-reader prefix of visitor messages (staff messages use `agent.name`) |
| `unread` | Screen-reader unread count, `:count` replaced |
| `email_hint` | Text of the email card after the visitor's first message |
| `email_label`, `email_placeholder` | Accessible name and placeholder of the email card's field |
| `email_save`, `email_saved` | Save button of the email card, and the line it collapses to |
| `reply_time_notice`, `reply_time_notice_no_email` | See "Live chat versus email fallback" |
| `privacy_note`, `privacy_link` | Note under the composer; `privacy_link` is the text of the `privacy_url` link |
| `error_generic` | Any failure without a package message (network, 419, 5xx other than 502) |
| `retry` | Retry button of the failed-send state |
| `quick_replies_label` | Accessible name of the quick-reply group |
| `closed_notice` | Shown under a conversation that closed while the widget was mounted: `GET conversation` stops returning it, so the widget keeps the thread on screen, marks it closed and stops polling; the next message starts a new conversation |

Behaviour the widget must honour:

- Mobile first, usable from 320px. The panel is a bottom sheet on small screens and a
  floating card on larger ones. `env(safe-area-inset-*)` is respected. Nothing the widget
  renders may create horizontal overflow.
- Bubble position: `position.bottom` / `bottom_mobile` (already resolved for this page)
  plus the measured height of any visible element matching an `avoid` selector, or any
  button or field (`button`, `input`, `select`, `textarea`, `[role="button"]`,
  `[contenteditable="true"]`), that overlaps the bubble's corner, so fixed bottom bars and
  controls are never covered. A fixed or sticky match (or one inside such an element), or
  one marked `data-support-chat-avoid`, counts where it is. Any other match counts where
  it comes to rest once the page and every scroller around it are scrolled to the end: a
  match the visitor can scroll clear of the bubble never lifts it, so the bubble does not
  jump while the page scrolls, and one that stays in the corner (the last button on a
  page, a composer at the foot of a full-height layout) lifts it once it is on screen.
  Matches are re-measured every second, so a bar that appears later is picked up. The safe-area
  inset is added on top. The teaser sits above the bubble and the desktop panel above
  that, so both follow the lift.
- Dialog semantics: `role="dialog"` with `aria-modal="true"`, labelled by `agent.name`, focus moves into the panel on open, Tab is
  trapped, Escape closes, focus returns to the bubble. `aria-live="polite"` on the message
  list. `prefers-reduced-motion` disables transitions.
- All message text is inserted with `textContent`. `http(s)` URLs are linkified by
  building anchor elements, never by `innerHTML`.
- Polling: `poll_seconds` while the panel is open and a reply is awaited, backing off to
  `poll_idle_seconds` and at most `poll_max_seconds`; paused while the tab is hidden;
  resumes on visibility. With `broadcast.enabled` and a global `window.Echo`, it listens
  on `channel_prefix + conversation.id` for `.conversation.updated` (so
  `ConversationUpdated::broadcastAs()` returns `conversation.updated`) and fetches on
  every event, and keeps a heartbeat poll just inside `live.presence_seconds` as a
  safety net. Without Echo the back-off also stops at that heartbeat while a reply is
  awaited or unread, so a visitor who is still on the site is never mailed as "gone".
  Without a conversation nothing polls.
- Survives Livewire `wire:navigate` page swaps: it re-mounts when its root element is
  replaced (on `livewire:navigated` and a one-second check) and never double-initialises
  (a second evaluation of the script only re-mounts). Tab-session state lives in
  `sessionStorage` under `support-chat:` (open panel, draft, trigger clocks, teasers shown,
  teaser greeting); dismissals and the cooldown live in `localStorage` under the same
  prefix.
- Failed sends: only the `message` of a 422, 429 or 502 response (and the 502's
  `fallback_email`, as a `mailto:` link) is shown; anything else shows
  `copy.error_generic`. The typed text is kept and a retry button resubmits it.
  Before that, a 419 from any POST (the session and its CSRF token expired while the page
  stayed open) is recovered once: the widget fetches `GET conversation`, takes the fresh
  token from its `csrf` field and repeats the request with it. Only when that second
  attempt fails, or the response carries no `csrf`, does the failed-send state appear.
  Every `GET conversation` response that carries `csrf` also replaces the token, so a
  visitor with an active poll rarely meets a 419 at all.
- Composer: Enter sends and Shift+Enter adds a line, except on coarse pointers, where
  Enter is a newline. The footer holds only the composer and the privacy note.
- Email card: anonymous visitors without a known email get one compact card at the end of
  the message list, after their first message: `copy.email_hint` with an email field and
  `copy.email_save`. Once the reply window passes, the same card shows
  `copy.reply_time_notice_no_email` with the same field (with a known email:
  `copy.reply_time_notice`, no field). So there is only ever one email field. Save posts
  to `POST email`; an address typed but not saved is sent as `email` with the next
  message. Either way the card collapses to the `copy.email_saved` line, which stays
  only while a reply is awaited: it goes away once staff has answered, and when the
  address is saved with nothing awaited it shows for six seconds. Identified visitors and
  visitors whose email is known never see the field.
- Quick replies show until the visitor has sent that exact text in the current
  conversation, and are hidden while a reply is awaited.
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
- Clicking the teaser opens the panel with the teaser text as the greeting. That greeting
  stays for the tab session on pages carrying the same trigger, and everywhere once a
  conversation exists.
- "First reached a matching page in this tab session" is remembered per trigger key in
  `sessionStorage`, so the `after_seconds` clock keeps running across page swaps and
  reloads.

## Abuse protection

- Honeypot field `website`.
- Rate limit `limits.per_minute` (default 6) and `limits.per_hour` (default 40) per
  visitor key (user id, else visitor token, else IP), plus a per-IP limit at twice those
  values. Only delivered messages count (not honeypot hits, duplicates or Slack
  failures), and an anonymous visitor's first message counts against the visitor token
  it created, so it and the messages that follow share one counter. 429 carries
  `Retry-After`.
- `limits.conversations_per_hour` (default 10) new conversations per IP, counted when a
  conversation (and its Slack thread) is started. Same 429 shape. This caps the expensive
  spam, since every new conversation pings staff, even for a sender who drops the cookie.
- `limits.message_length` (default 2000). Bodies are trimmed and stripped of control
  characters; they are stored and rendered as plain text.
- Duplicate guard `limits.duplicate_seconds` (default 30).

## Retention

`support-chat:prune` deletes conversations (and their messages) whose last activity is
older than `retention.days` (default 365) and closes conversations idle for
`retention.auto_close_days` (default 30). Last activity is the latest of `created_at`,
`last_visitor_message_at` and `last_staff_message_at`; polls (`last_seen_at`) do not count.
Proactive states untouched for `retention.days` are deleted too. The service provider
registers it daily with a `when(SupportChat::active())` filter (config can change after
boot), so the host scheduler file is not touched.

## Testing approach

Package tests live in `tests` and run on Orchestra Testbench (`composer test`, and on
every push in GitHub Actions). They bind `Testing\FakeContextProvider` and
`Testing\FakeSlackClient`, never a host class, and an architecture test asserts that
nothing in `Deinte\SupportChat` uses the `App` namespace. Host apps test their own
wiring (context provider, views, admin) in their own suites.
