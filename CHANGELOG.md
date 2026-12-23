# Changelog

All notable changes to `deinte/support-chat` are documented in this file.

## 2.8.0 - 2026-12-23

- Host stylesheets: `stylesheets` in the config, or `:stylesheets` on the widget tag, loads
  your own CSS inside the widget's shadow root after its own, for changes the theme
  variables cannot make. See "Restyling" in the README.
- The team avatar carries `sc-face--agent`, so host CSS can style it apart from the staff
  faces on replies.

## 2.7.0 - 2026-12-20

- The bubble no longer covers a button or field the visitor cannot scroll out from under
  it, such as a message composer at the foot of a full-height page or the last button on
  a page. It lifts above them without an `avoid` selector or `data-support-chat-avoid`.
  Controls the visitor can scroll clear still pass under it, so the bubble does not jump
  while the page scrolls. `avoid` matches that are not fixed or sticky now count by the
  same rule instead of being ignored.

## 2.6.0 - 2026-12-16

- Emoji in a Slack reply arrive as the emoji itself instead of `:tada:`. Slack writes every
  emoji as its name; standard names and skin tones are now turned into Unicode before the
  reply is stored, so the widget, the reply mail and the host app all show them. Custom
  workspace emoji have no Unicode form and stay as written.

## 2.5.3 - 2026-12-11

- A host config published before 2.4 has no `slack.presence` key, and its `slack` array
  replaces the package's, so the 🟢 presence reaction was off there. A missing key now
  means the default (`large_green_circle`); only an explicit `null` switches it off.

## 2.5.2 - 2026-12-11

- The 🟢 presence reaction is queued after the transaction that starts a chat commits. A
  worker that picked it up earlier found no conversation and dropped the mark for good.

## 2.5.1 - 2026-12-11

- A broadcaster that fails (Reverb or Pusher down, wrong keys) is now reported through the
  exception handler at most once an hour (`SupportChat::BROADCAST_REPORT_SECONDS`), so
  error tracking alerts; every failure is still logged as a warning. Replies keep arriving
  by polling meanwhile.

## 2.5.0 - 2026-12-11

- A signed-in visitor's own profile picture shows on their messages in Slack: the context
  provider passes it as `VisitorContext::$avatarUrl` (https only, stored in the
  conversation context as `avatar_url`, also when they sign in mid-chat). Without one the
  initials picture or `slack.visitor_icon` is used, as before.

## 2.4.0 - 2026-12-11

- The mailed continue link reopens a chat that belongs to an account in a browser that is
  not signed in to it (it opened a new, empty chat before). The link sets a
  `support_chat_continue` cookie for `continue.link_days`; without it such a chat stays
  closed to signed-out visitors, as before.
- Visitor messages written that way are stored with `via_mail_link` (new column) and say
  "Not signed in: sent through the link in the email" in Slack (copy key
  `slack_via_mail_link`). They never change the account's email address.
- Staff see who is still on the site: a 🟢 reaction (`slack.presence`) on the thread starter
  while the widget checks in, taken off by the new `support-chat:presence` command
  (scheduled every minute) once the visitor leaves or the chat closes.
  `Conversation::visitorOnline()` and `SupportChat::onlineSeconds()` expose the same state
  to the host. New column `presence_marked_at`; `SlackClient` gains `removeReaction()`.
- Elements marked `data-support-chat-avoid` always lift the bubble, also when they are not
  fixed or sticky (a composer at the foot of a full-height layout).

## 2.3.0 - 2026-12-11

- A bot that is not in the support channel (`not_in_channel`) joins it through
  `conversations.join` and posts again, so a missing `/invite` no longer drops visitor
  messages. Needs the new optional `channels:join` scope and a public channel.
- Slack errors that only a setup change fixes (`not_in_channel`, `channel_not_found`,
  `invalid_auth`, `token_revoked`, `missing_scope`, …) are now reported through the
  exception handler instead of only logged as a warning, so error tracking alerts on
  them. Passing failures (`ratelimited`, timeouts, 5xx) stay warnings.
  `SlackException::isSetupProblem()` tells the two apart.

## 2.2.0 - 2026-12-06

- The widget says "also emailed" under a staff reply that went out by mail: messages in
  the conversation payload carry `mailed_at`, and a known message picks it up on the next
  poll. New copy key `mailed`.

## 2.1.0 - 2026-12-06

- Visitors get a profile picture with their initials in Slack instead of the emoji: from
  their name, else their email, on a colour of their own. The app serves it at
  `avatars/{initials}/{colour}.png` (only initials in the URL, cached for a year), drawn
  with GD and the bundled Inter font (OFL). Anonymous visitors, apps without GD or an
  http URL keep `slack.visitor_icon`; `slack.visitor_avatars` switches it off.

## 2.0.0 - 2026-12-06

- The Slack thread shows who said what: visitor messages are posted under the visitor's
  name (or email) with `slack.visitor_icon`, replies sent from the host under the staff
  member's name and picture (`Slack\Data\SlackIdentity`, needs the
  `chat:write.customize` scope; without it they are posted as the bot, as before).
- Read receipts in Slack: staff replies get 👀 once the visitor read them in the chat and
  📧 once they were mailed (`slack.receipts`, needs `reactions:write`; queued job
  `Jobs\MarkRepliesInSlack`).
- **Breaking for own `SlackClient` implementations:** `postMessage()` takes an optional
  `?SlackIdentity $as`, and the contract has a new `addReaction()`. See UPGRADING.md.
- New copy key `slack_visitor_name`.

## 1.2.0 - 2026-12-06

- `SlackPresenceAvailability` needs no user ids any more: it watches the Slack users who
  answered a chat in the last `availability.detect_days` (30) days. Until someone has
  answered, the opening hours decide. `availability.slack_user_ids` still overrides.

## 1.1.0 - 2026-12-06

- New availability state `Reachable`: with `SlackPresenceAvailability`, staff who are away
  in Slack during the opening hours (or when no hours are set) show as reachable instead
  of away, since a new chat notifies their phone and they are often back within minutes.
  Outside the hours it stays `Away`; anyone active in Slack is `Online` at any hour.
- The widget renders it as a ring in the online colour (`--sc-reachable` to change it)
  with the new copy key `reachable`.

## 1.0.0 - 2026-12-06

A real package now: installable with Composer, documented, analysed and tested on its own.

- The Slack Web API is called through a Saloon connector (`Slack\SlackConnector`) with
  `chat()` and `users()` resources, one request class per endpoint and typed responses.
  `HttpSlackClient` stays the default `SlackClient` and now wraps that connector.
- `SlackClient::presence()` returns `Enums\SlackPresence` and `SlackClient::userInfo()`
  returns `Slack\Data\SlackUser` (see UPGRADING.md if you wrote your own client).
- Built on `spatie/laravel-package-tools`, with a `support-chat:install` command.
- Translations moved to `resources/lang`; their publish tag is now
  `support-chat-translations` (was `support-chat-lang`).
- Websockets stay optional: nothing requires Reverb, Pusher or Echo, and tests pin that.
- PHPStan (Larastan, level 6) and Pint in CI.

## 0.2.0 - 2026-12-06

- First release from its own repository, merging the Spot Workshops fork: staff Slack
  pictures, deferred boot, hidden pages, broadcasting with an optional Echo script,
  replies written in the host app, chat handover on sign-in.
- The mail fallback mails once the visitor has left (no widget heartbeat) instead of
  after a fixed delay; a polling widget keeps its heartbeat while a reply is pending.
- Stand-alone Testbench suite and CI.

## 0.1.0 - 2026-11-30

- Initial version inside the Digitale Uitnodiging repository.
