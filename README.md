# Support chat for Laravel, answered from Slack

[![Tests](https://github.com/deinte/support-chat/actions/workflows/run-tests.yml/badge.svg)](https://github.com/deinte/support-chat/actions/workflows/run-tests.yml)
[![Latest version](https://img.shields.io/github/v/tag/deinte/support-chat?label=version)](https://github.com/deinte/support-chat/tags)
[![License](https://img.shields.io/github/license/deinte/support-chat)](LICENSE.md)

A support chat bubble for Laravel apps. Each visitor conversation becomes one thread in a
Slack channel. When someone on your team replies in that thread, the reply shows up in the
visitor's widget, with the replier's Slack name and picture. If the visitor has left, the
reply is emailed with a signed "continue the chat" link.

- **No websockets needed.** The widget polls, and the mail fallback knows from that poll
  when a visitor has left. Reverb, Pusher or Ably only make replies arrive instantly
  ([optional](#broadcasting-optional)); nothing in the package requires them.
- **No build step.** The widget is plain ES2020 and CSS, served by a package route and
  rendered in a shadow root, so your CSS and its CSS never meet.
- **Yours to style.** Copy, colours, fonts, position, opening hours and proactive teasers
  are config; who the visitor is and what staff see arrive through small contracts.
- **Off by default.** While it is off, or on without Slack configured, there is no widget
  markup and every package route answers 404.
- Slack is called through a [Saloon](https://docs.saloon.dev) connector.

The full contract (JSON shapes, status codes, widget behaviour) is in
[`docs/architecture.md`](docs/architecture.md).

## Requirements

PHP 8.3+, Laravel 12 or 13, a queue worker that honours delays (Redis, database, SQS) and a
Slack workspace where you can create an app.

## Install

```bash
composer require deinte/support-chat
php artisan support-chat:install
```

The install command publishes `config/support-chat.php` and runs the migrations. The
service provider is auto-discovered. Publish tags: `support-chat-config`,
`support-chat-migrations`, `support-chat-views`, `support-chat-translations`.

Until the package is listed on Packagist, add its repository to the app's `composer.json`
first:

```json
"repositories": [
    { "type": "vcs", "url": "https://github.com/deinte/support-chat.git" }
],
"require": { "deinte/support-chat": "^1.0" }
```

To work on the package from an app, swap that entry for a path repository pointing at a
local clone (`{ "type": "path", "url": "../support-chat", "options": { "symlink": true } }`)
and require `"deinte/support-chat": "*@dev"`; switch back before committing.

### Host wiring

1. Put the component in every layout where the bubble should appear, just before `</body>`:

   ```blade
   <x-support-chat::widget />
   ```

   It renders nothing while the feature is inactive.

2. Bind your own `ContextProvider` (see below) so staff know who they are talking to.
3. Make sure the scheduler runs (`php artisan schedule:run` every minute). The package
   schedules `support-chat:prune` itself.
4. Make sure a queue worker runs. The Slack event job and the fallback mail are queued.
   The fallback delays need a queue that honours delays (Redis, database, SQS). With the
   `sync` driver the mail goes out immediately, even for a live reply the visitor is about
   to read in the widget.

Package routes are registered in the service provider's `boot()`, before your own route
files, so a catch-all such as `Route::any('/{any}')` never shadows them. If your app serves
several hosts, set `SUPPORT_CHAT_DOMAIN` to pin the routes to one of them.

The Slack webhook routes live outside the `web` middleware group (no session, no CSRF).
If your app adds CSRF exceptions by path, nothing is needed for them.

## Configuration

| Key | Env | Default | Meaning |
| --- | --- | --- | --- |
| `enabled` | `SUPPORT_CHAT_ENABLED` | `false` | Master switch |
| `boot` | `SUPPORT_CHAT_BOOT` | `inline` | `deferred` keeps the markup free of visitor data (safe on cached pages) and boots per page through `GET {prefix}/boot` |
| `hidden.routes` / `hidden.paths` | | `[]` | Pages without the bubble |
| `queue` | `SUPPORT_CHAT_QUEUE` | `null` (app default) | Queue for the Slack event job, the fallback mail and broadcasts |
| `routes.prefix` | `SUPPORT_CHAT_PREFIX` | `support-chat` | URL prefix of every package route |
| `routes.domain` | `SUPPORT_CHAT_DOMAIN` | `null` | Restrict the routes to one host |
| `routes.middleware` | | `['web']` | Middleware of the widget API, continue link |
| `routes.webhook_per_minute` | | `600` | Throttle of the Slack and inbound webhooks, per IP |
| `slack.bot_token` | `SLACK_SUPPORT_BOT_TOKEN` | | Bot token (`xoxb-…`) |
| `slack.signing_secret` | `SLACK_SUPPORT_SIGNING_SECRET` | | Signing secret of the Slack app |
| `slack.channel` | `SLACK_SUPPORT_CHANNEL` | | Channel id (`C…`) the threads go to |
| `slack.timeout` | `SLACK_SUPPORT_TIMEOUT` | `5` | Seconds a visitor's request waits for Slack before 502 |
| `slack.close_command` | | `!close` | A thread reply that is exactly this closes the conversation |
| `slack.bot_user_id` | `SLACK_SUPPORT_BOT_USER_ID` | `null` | The bot's user id; optional, it is also read from every event |
| `slack.staff_names` | | `[]` | Slack user id => name stored with that person's replies; others are looked up with `users.info` |
| `slack.staff_avatars` | | `[]` | Slack user id => picture URL stored with that person's replies; others come from `users.info` (`image_72`) |
| `slack.staff_name_cache_seconds` | | `86400` | Cache of a `users.info` name lookup |
| `slack.presence` | | `large_green_circle` | Reaction on the thread starter while the visitor is on the site; `null` leaves it out |
| `contracts.*` | | see below | Implementations of the contracts |
| `live.reply_window_seconds` | `SUPPORT_CHAT_REPLY_WINDOW` | `300` | Reply window for live chat |
| `live.presence_seconds` | `SUPPORT_CHAT_PRESENCE_SECONDS` | `45` | A visitor whose widget polled this recently is "here" |
| `fallback_email` | `SUPPORT_CHAT_FALLBACK_EMAIL` | `null` | Shown as a mailto link when Slack is down |
| `fallback.delay_seconds` | `SUPPORT_CHAT_FALLBACK_DELAY` | `60` | Grace period before an async reply is mailed |
| `fallback.live_unread_seconds` | | `600` | A live reply still unread after this is mailed too; `null` disables |
| `fallback.reply_to` | `SUPPORT_CHAT_REPLY_TO` | `null` | Reply-To of the fallback mail; `{conversation}` becomes the public id |
| `fallback.mailer` | | `null` | Mailer to use; `null` is the default mailer |
| `continue.link_days` | | `7` | Validity of the signed continue link |
| `continue.redirect_to` | `SUPPORT_CHAT_CONTINUE_URL` | `/` | Where the continue link lands (`?support-chat=open` is appended) |
| `availability.manual` | `SUPPORT_CHAT_AVAILABLE` | `null` | `true`/`false` forces online/away; unset or empty is automatic |
| `availability.timezone` | `SUPPORT_CHAT_TIMEZONE` | `APP_TIMEZONE` | Time zone of the opening hours |
| `availability.hours` | `SUPPORT_CHAT_HOURS` | `null` | `"mon-fri 09:00-17:30; sat 10:00-12:00"` or `['mon' => ['09:00', '17:30'], 'sun' => null, …]` |
| `availability.slack_user_ids` | `SUPPORT_CHAT_SLACK_USER_IDS` | `[]` | Optional. `SlackPresenceAvailability` finds its staff by itself (see `detect_days`); ids listed here override that |
| `availability.detect_days` | | `30` | `SlackPresenceAvailability` watches the Slack users who answered a chat this recently: active is online; away is reachable inside the hours, away outside them |
| `availability.cache_seconds` | | `60` | Cache of the presence lookup |
| `broadcast.enabled` | `SUPPORT_CHAT_BROADCAST` | `false` | Push a nudge to the widget when a reply arrives |
| `broadcast.channel_prefix` | | `support-chat.` | Public channel name prefix |
| `limits.message_length` | | `2000` | Max characters per message |
| `limits.per_minute` / `per_hour` | | `6` / `40` | Messages per visitor; twice that per IP |
| `limits.duplicate_seconds` | | `30` | The same text again within this window is not resent |
| `limits.conversations_per_hour` | | `10` | New conversations (Slack threads) per IP |
| `retention.days` | `SUPPORT_CHAT_RETENTION_DAYS` | `365` | Conversations inactive this long are deleted |
| `retention.auto_close_days` | `SUPPORT_CHAT_AUTO_CLOSE_DAYS` | `30` | Conversations inactive this long are closed |
| `timing.poll_seconds` | `SUPPORT_CHAT_POLL_SECONDS` | `4` | Fast poll while a reply is awaited |
| `timing.poll_idle_seconds` / `poll_max_seconds` | | `20` / `60` | Back-off of the poll |
| `agent.name` / `role` / `avatar` | | `null` | Header of the panel; `name` also signs the mail |
| `copy` | | `[]` | Override any string of `resources/lang/*/support-chat.php` by key: widget, errors, Slack labels, mail and the expired page |
| `quick_replies` | | `[]` | Suggested first questions |
| `privacy_url` | | `null` | Link under the composer |
| `position` | | `side 20, bottom 20, bottom_mobile 16` | Bubble offsets in px; `avoid` selectors of fixed bars to stay above (elements marked `data-support-chat-avoid` always count, fixed or not; buttons and fields that cannot be scrolled out of the bubble's corner count without a selector); `pages` overrides per route or path |
| `proactive.*` | | see below | Proactive teasers |
| `theme` | | `[]` | `['primary' => '#4A1F3D']` becomes `--sc-primary: #4A1F3D` on the widget root |
| `stylesheets` | | `[]` | URLs of host stylesheets loaded inside the widget after its own CSS (see [Restyling](#restyling)) |

Theme variable names and the copy keys the widget reads are listed in
[`docs/architecture.md`](docs/architecture.md#theme-variables). English and Dutch defaults
ship with the package; publish the lang files or use `copy` to change them.

## Restyling

The widget renders in a shadow root, so page CSS cannot reach it. Theme variables
(`theme`) cover colours, fonts, radii and the like. For anything else, hand the widget
your own stylesheets; they load inside the shadow root after the widget's CSS, so your
rules win at equal specificity:

```blade
<x-support-chat::widget :stylesheets="[Vite::asset('resources/css/support-chat.css')]" />
```

or `'stylesheets' => ['/css/support-chat.css']` in the config. A stylesheet that fails to
load is skipped. Class names are the widget's internal markup (`sc-*`) and may change
between minor versions; `sc-face--agent` marks the team avatar in the header, the bubble
and the greeting, apart from staff faces on replies. For example, a seasonal hat:

```css
.sc-face--agent::after {
    content: '';
    position: absolute;
    inset: -25%;
    background: url('/img/hat.svg') center / contain no-repeat;
    pointer-events: none;
}
```

## Contracts

Bind your own class in `config/support-chat.php` under `contracts`:

| Contract | Key | Default |
| --- | --- | --- |
| `Contracts\ContextProvider` | `context_provider` | `Support\NullContextProvider` (everyone anonymous) |
| `Contracts\Availability` | `availability` | `Availability\ScheduleAvailability` (or `Availability\SlackPresenceAvailability`) |
| `Contracts\ReplyNotifier` | `reply_notifier` | `Mail\MailReplyNotifier` |
| `Contracts\InboundEmailDriver` | `inbound_email_driver` | `Inbound\NullInboundEmailDriver` |
| `Contracts\SlackClient` | `slack_client` | `Slack\HttpSlackClient` |
| `Contracts\StaffNameResolver` | `staff_name_resolver` | `Slack\SlackStaffNameResolver` (`slack.staff_names`, then `users.info`) |

### Context provider

`facts` and `adminUrl` go to Slack only, never to the browser. Send only what staff need
to help: no secrets, no tokens, no more personal data than necessary.

```php
use Deinte\SupportChat\Contracts\ContextProvider;
use Deinte\SupportChat\Data\VisitorContext;
use Illuminate\Http\Request;

final class AppContextProvider implements ContextProvider
{
    public function resolve(Request $request, ?string $pageUrl = null): VisitorContext
    {
        $user = $request->user();

        if ($user === null) {
            return new VisitorContext;
        }

        return new VisitorContext(
            userId: (string) $user->getKey(),
            name: $user->name,
            email: $user->email,
            facts: [
                'Account created' => $user->created_at->toDateString(),
                'Subscription' => $user->subscription_status ?? 'none',
            ],
            adminUrl: url("/admin/users/{$user->getKey()}"),
            // Optional: their profile picture on their messages in Slack (https only).
            avatarUrl: $user->avatar_url,
        );
    }
}
```

```php
// config/support-chat.php
'contracts' => [
    'context_provider' => App\Support\AppContextProvider::class,
    // ...
],
```

**Signing in mid-chat.** A visitor who starts a chat anonymously and then signs in keeps
that chat. The first widget request with their session (usually the boot of the next
page) moves the conversation to the account: name, email and the provider's facts and
`adminUrl` are merged into it, and `AnnounceIdentifiedVisitor` posts who it was into the
Slack thread (queued, once). After they sign out, the cookie no longer opens the chat
of the account, so nothing is left behind on a shared device.

### Reply notifier

`notify(Conversation $conversation, Collection $messages, string $continueUrl)` receives
the unread staff messages (oldest first) and a signed link. The default sends
`Mail\StaffReplyMail` synchronously (the calling job is already queued). Replace it to
send through another channel.

### Testing in your app

```php
use Deinte\SupportChat\Data\VisitorContext;
use Deinte\SupportChat\Testing\FakeContextProvider;
use Deinte\SupportChat\Testing\FakeSlackClient;

$slack = FakeSlackClient::install();
FakeContextProvider::install(new VisitorContext(userId: '1', name: 'Test'));

// ... exercise your page ...

$slack->assertThreadStarted();
$slack->failWith('channel_not_found'); // the next call throws a SlackException
$slack->users['U0123'] = ['profile' => ['first_name' => 'Sam']]; // what users.info answers
```

## Cached pages and single-page apps

With `boot => 'deferred'` the widget markup is the same for every visitor: no CSRF token,
unread count, availability or teasers. The widget starts hidden and asks
`GET {prefix}/boot?url=<page>` for that part, which also says whether the page shows the
bubble (`hidden`). It asks again after every client-side navigation: Inertia's
`inertia:navigate`, `popstate`, or a `support-chat:navigate` event the host dispatches.
Route-name patterns of teasers, positions and `hidden` are matched against the reported
URL. The boot answer is `Cache-Control: no-store`.

## Staff replies from outside Slack

`Actions\SendStaffReply::execute($conversation, $body, $authorName, $authorAvatar)` lets
the host answer from its own admin or an agent tool. The reply is posted into the Slack
thread by the bot (labelled with the author's name) and then delivered exactly like a
Slack reply. When Slack is down the visitor still gets it; the message then has no
`slack_ts`.

Every staff message carries `author_name` and `author_avatar` in the widget API; the
widget shows that person's name and picture instead of the configured agent.

The mailed continue link is signed for the host the conversation started on
(`context.origin`), so apps serving several domains send visitors back to their own site.

A chat that belongs to an account normally only opens for that signed-in account: signing
out on a shared device must not leave it in the bubble. The continue link proves access to
the chat's mailbox, so it also reopens such a chat in a browser that is not signed in (for
`continue.link_days`). Messages written that way are stored with `via_mail_link` and carry
"Not signed in: sent through the link in the email" above them in Slack, and they never
change the account's email address.

### Is the visitor still there?

While the visitor's widget checks in (`Conversation::visitorOnline()`, within
`SupportChat::onlineSeconds()`: the presence window or the slowest poll, plus 15 seconds),
the thread's first message carries the `slack.presence` reaction (🟢), so the channel shows
who is still around without opening a thread. The `support-chat:presence` command, scheduled
every minute by the package, takes it off once they leave or the chat closes. Needs
`reactions:write`.

## Proactive triggers

```php
'proactive' => [
    'session_max' => 1,       // teasers per tab session
    'cooldown_hours' => 24,   // after any teaser, before the next
    'dismiss_days' => 30,     // a dismissed trigger stays away this long
    'max_shows' => 3,         // identified users see one trigger at most this often
    'triggers' => [
        [
            'key' => 'pricing',            // stable id
            'routes' => ['pricing.*'],     // route-name patterns (Str::is)
            'paths' => ['pricing'],        // path patterns (Request::is)
            'after_seconds' => 30,         // after this long on matching pages, or null
            'idle_seconds' => null,        // after this long without input, or null
            'audience' => 'all',           // all | guest | auth
            'message' => 'Questions about the plans?',
        ],
    ],
],
```

Only triggers matching the current page and audience are sent to the browser. For
identified visitors the server also leaves out dismissed, exhausted and cooling-down
triggers (recorded through `POST {prefix}/proactive`). The widget enforces the rest:
never while typing, clicking, with the panel open or with an existing conversation.

## Slack

### The Slack API client

`Contracts\SlackClient` is what the package calls: `postMessage()`, `presence()` and
`userInfo()`. The default `Slack\HttpSlackClient` sends them through
`Slack\SlackConnector`, a Saloon connector you can also use directly:

```php
use Deinte\SupportChat\Slack\Data\PostMessageData;
use Deinte\SupportChat\Slack\SlackConnector;

$slack = app(SlackConnector::class); // bot token and timeout from config

$slack->chat()->postMessage(new PostMessageData('C0123456789', 'Hello'));
$slack->users()->presence('U0123ABCD');  // SlackPresence::Active or ::Away
$slack->users()->info('U0123ABCD');      // SlackUser with name() and avatar
```

Slack answers most errors with HTTP 200 and `"ok": false`; the connector treats those as
failures too, so every failure is a `SlackException` carrying Slack's error code (or
`timeout`, `http_{status}`, `invalid_response`).

### Handled and ignored events

The app subscribes to `message.channels` (and `message.groups` for a private channel). A
message becomes a staff reply only when:

- `type` is `message` and `subtype` is absent, `file_share` or `thread_broadcast`;
- it has no `bot_id` and its `user` is not the bot itself;
- `channel` and `thread_ts` belong to a conversation and `ts` differs from `thread_ts`;
- the text is not empty.

Everything else is ignored: `message_changed`, `message_deleted`, `channel_join`,
`bot_message`, top-level messages, other channels. `url_verification` is answered with
the challenge. Slack retries are harmless: `(conversation, ts)` is unique. Requests are
verified with the signing secret and refused (403) when older than five minutes.

Staff text is flattened from mrkdwn to plain text, and Slack emoji names (`:tada:`,
`:+1::skin-tone-3:`) become the emoji itself. Custom workspace emoji stay as written. A reply of exactly `!close` closes the
conversation; the visitor's next message starts a new thread.

### App manifest

```yaml
display_information:
  name: Support Chat
  description: Website chat conversations, one thread per visitor
features:
  bot_user:
    display_name: Support Chat
    always_online: true
oauth_config:
  scopes:
    bot:
      - chat:write            # post thread starters and visitor messages
      - chat:write.customize  # post visitor messages under the visitor's name
      - channels:history      # receive message events in a public channel
      - channels:join         # join the public channel by itself when it was not invited
      - groups:history        # only needed for a private channel
      - reactions:write       # mark replies read (👀) or mailed (📧), and visitors online (🟢)
      - users:read            # Slack presence, staff reply names and pictures
settings:
  event_subscriptions:
    request_url: https://example.com/support-chat/slack/events
    bot_events:
      - message.channels
      - message.groups      # only needed for a private channel
  org_deploy_enabled: false
  socket_mode_enabled: false
  token_rotation_enabled: false
```

Only `chat:write` and the history scopes are required; every other scope adds something
and the chat works the same without it (a notice is logged once a day):

- `chat:write.customize`: visitor messages show in the thread under the visitor's name
  (`Marie (visitor)`, or their email, else "Anonymous visitor") with their own profile
  picture when the context provider passes an https `avatarUrl`, else a picture of their
  initials (from the name, else the email; served by your app at
  `/support-chat/avatars/{initials}/{colour}.png`, needs GD with FreeType and an https
  URL; anonymous visitors get `slack.visitor_icon`), and replies sent from your own admin under that staff member's
  name and picture. Without it everything is posted as the bot.
- `reactions:write`: staff replies get a reaction once they reach the visitor: 👀 when
  the visitor read them in the chat, 📧 when they went out by mail. Change or switch off
  the emoji in `slack.receipts`. The thread starter carries 🟢 while the visitor is on the
  site (`slack.presence`).
- `channels:join`: when the bot is not a member of a public channel (never invited, or
  removed), it joins it and posts again instead of failing with `not_in_channel`. A
  private channel still needs `/invite`.
- `users:read`: needed by `SlackPresenceAvailability` (`users.getPresence`). Each staff
  reply is also stored with the replier's name and picture from `users.info`
  (`author_name`, `author_avatar`). Without it the name stays empty unless
  `slack.staff_names` maps that user id; replies are delivered the same either way.

### Setup steps

1. Create the app at <https://api.slack.com/apps> → **Create New App** → **From a
   manifest**, pick the workspace and paste the manifest (with your own domain in
   `request_url`; leave it for step 5 if the app is not deployed yet).
2. Create or pick a channel, e.g. `#support`, and invite the bot: `/invite @Support Chat`.
   Copy the channel id (channel details → bottom of the About tab, `C…`). With the
   `channels:join` scope a public channel needs no invite: the bot joins on its first post.
3. **Install to Workspace**. Copy the **Bot User OAuth Token** (`xoxb-…`, under OAuth &
   Permissions) and the **Signing Secret** (under Basic Information).
4. Set the environment and enable the feature:

   ```dotenv
   SLACK_SUPPORT_BOT_TOKEN=xoxb-your-bot-token
   SLACK_SUPPORT_SIGNING_SECRET=your-signing-secret
   SLACK_SUPPORT_CHANNEL=C0123456789
   SUPPORT_CHAT_ENABLED=true
   ```

5. Deploy, then under **Event Subscriptions** set the Request URL to
   `https://your-app.example/support-chat/slack/events`. Slack sends a `url_verification`
   request; the page shows **Verified** once the package has answered it. Save changes
   (reinstall the app when Slack asks).

## Live chat and the email fallback

When a staff reply arrives:

1. The conversation becomes `waiting` and, with broadcasting on, the widget is nudged.
2. The reply is **live** when it arrives within `live.reply_window_seconds` (300) of the
   visitor's last message **and** the visitor's widget polled within
   `live.presence_seconds` (45). Both bounds are inclusive. Otherwise it is **async**.
3. `SendReplyFallback` is queued: after `fallback.delay_seconds` (60) for async replies,
   after `live.presence_seconds` for live ones. One pending job per conversation.
4. The job mails every staff message newer than the visitor's last read and not mailed
   before, in one mail with a signed continue link, **as soon as the visitor is gone**
   (no widget heartbeat within `live.presence_seconds`). While they are still on the
   site it checks again every `live.presence_seconds`, and mails anyway once the oldest
   unread reply is older than `fallback.live_unread_seconds` (600; null: never while
   they stay). It sends nothing when they read the replies in the widget, or when the
   conversation has no email address.

These delays need a queue driver that honours them; with `sync` the job runs at once
and does not check again.

So a reply the visitor reads never produces mail, a reply to a visitor who left is
mailed within a minute, and several quick replies become one mail. Anonymous visitors can
leave an address in the widget; identified visitors use the email from the context
provider. An address left after the first message is posted into the Slack thread, so
staff see it too.

## Broadcasting (optional)

Polling is enough. For instant delivery:

1. Configure a broadcaster (Reverb, Pusher, Ably) and provide Laravel Echo, either on the
   page as `window.Echo` or as a module script that sets it. Pass that script's URL as
   `<x-support-chat::widget :echo-script="..." />` (or `broadcast.script`): the widget
   loads it only once the visitor has a conversation, so pages where nobody chats never
   open a websocket.
2. Set `SUPPORT_CHAT_BROADCAST=true`.

The package then broadcasts `Events\ConversationUpdated` (`ShouldBroadcastNow`, no extra
queue hop) as `conversation.updated` on the public channel `support-chat.{public_id}`
with an empty payload. It is only a nudge: the widget fetches through its normal
cookie-protected endpoint, so the channel leaks nothing and needs no auth route. A
broadcaster that is down is logged and ignored; the reply is never lost. With Echo
connected the widget keeps a heartbeat poll just inside `live.presence_seconds`, so the
visitor stays "present" and the email fallback knows when they leave. Without Echo the
poll does the same while a reply is awaited or unread, so polling alone also mails only
once the visitor has left.

## Inbound email replies (not built in)

With the default `NullInboundEmailDriver`, `POST {prefix}/inbound/email` answers 404 and
visitors reply through the continue link. To let them answer the mail itself:

1. Set `SUPPORT_CHAT_REPLY_TO` to an address that carries the conversation token, e.g.
   `support+{conversation}@inbound.example.com` (`{conversation}` is replaced by the
   conversation's public id).
2. Route that address to an inbound provider (Postmark Inbound, Mailgun Routes, SES)
   that posts to `https://your-app.example/support-chat/inbound/email`.
3. Implement `Contracts\InboundEmailDriver::parse()`: verify the provider's signature,
   take the public id from the recipient, the sender address, and the reply text without
   the quoted history, and return `new InboundEmail($publicId, $from, $text)` (or `null`
   to refuse). Bind it under `contracts.inbound_email_driver`.

The package then posts the text into the conversation's Slack thread, but only when the
sender matches the conversation's email and the conversation is still open.

## Retention

`support-chat:prune` runs daily while the feature is active. It deletes conversations
and their messages after `retention.days` (365) without a message from either side, and
closes conversations after `retention.auto_close_days` (30). Widget polls do not count
as activity. The conversation stores no IP address and only the browser and OS family,
never the full user agent. Logs carry the Slack error code and the conversation's public
id, never a token or a message body.

## Development

```bash
composer test      # Pest on Orchestra Testbench
composer format    # Pint
composer analyse   # PHPStan (Larastan, level 6); run it on PHP 8.3 or 8.4
```

`dev/` holds a mock harness for the widget alone (`node dev/server.mjs`), see
[`dev/README.md`](dev/README.md).

## Changelog and upgrading

See [CHANGELOG.md](CHANGELOG.md) and [UPGRADING.md](UPGRADING.md).

## License

MIT. See [LICENSE.md](LICENSE.md).
