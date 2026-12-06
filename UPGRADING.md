# Upgrading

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
