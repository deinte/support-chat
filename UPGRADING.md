# Upgrading

## From 1.x to 2.0

Nothing changes for apps that use the default Slack client (`HttpSlackClient`) or
`FakeSlackClient`. Add the `chat:write.customize` and `reactions:write` bot scopes to the
Slack app and reinstall it to get names and receipts in the thread.

- **Own `SlackClient` implementation:** add the parameter
  `?Deinte\SupportChat\Slack\Data\SlackIdentity $as = null` to `postMessage()` (send it
  as `username` / `icon_url` / `icon_emoji`, or ignore it), and implement
  `addReaction(string $channel, string $timestamp, string $emoji): void` (a no-op is fine).
- **Published config:** add `slack.visitor_icon` and `slack.receipts` from the package
  config if you want to change them; the defaults apply otherwise.

## From 0.2 to 1.0

Nothing changes for apps that use the default Slack client and the shipped translations.

- **Own `SlackClient` implementation:** `presence()` now returns
  `Deinte\SupportChat\Enums\SlackPresence` (was the string `'active'` or `'away'`), and
  `userInfo()` returns `Deinte\SupportChat\Slack\Data\SlackUser` (was the raw `user`
  array). `SlackUser::fromArray($user)` turns a users.info `user` object into one.
- **Published translations:** publish them again with
  `php artisan vendor:publish --tag=support-chat-translations` (the old tag was
  `support-chat-lang`). Already published files keep working.
- `FakeSlackClient` is unchanged for tests: keep filling `$fake->users[...]` with
  users.info arrays and `$fake->presence[...]` with `'active'` / `'away'`.
