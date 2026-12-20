# Widget development harness

Develop and review the widget without the PHP backend. Node 18+, no dependencies.

```bash
node packages/support-chat/dev/server.mjs          # http://localhost:4800
PORT=5000 TEASER_AFTER=3 REPLY_WINDOW=60 node packages/support-chat/dev/server.mjs
```

`server.mjs` implements the widget endpoints from `docs/architecture.md` in memory and
serves `widget.js` / `widget.css` straight from `resources/`, so a browser reload picks up
every edit. The demo payload and theme (Dutch copy, host brand) live in `server.mjs`; the
package defaults stay neutral.

Pages, one per host case: `/` (plain), `/prijzen` (proactive trigger, fixed pay bar on
phones), `/onboarding` (fixed wizard bar on phones), `/evenement` (`[data-bottom-nav]`),
`/gasten` (bottom nav plus a floating button), `/berichten` (full-height thread whose
composer sits at the foot without being fixed or marked). The header links use a stand-in for
Livewire's `wire:navigate` (body swap, scripts re-run, `livewire:navigated`).

The dev panel on every page, or these calls:

| Call | Effect |
| --- | --- |
| `POST /dev/reply {body}` | Staff reply on the latest open conversation, as if from Slack |
| `POST /dev/slack {fail: true\|false}` | Next sends answer 502 with `fallback_email` |
| `POST /dev/csrf {expire?, broken?, omit?}` | `expire` rotates the token (the page's goes stale, 419 until the widget renews it); `broken` makes every POST 419; `omit` drops `csrf` from `GET conversation` |
| `POST /dev/availability {value}` | `online`, `away` or `unknown` for the next fetch |
| `POST /dev/age {seconds}` | Shift the conversation into the past (reply-time notice) |
| `POST /dev/close` | Close the conversation (`!close`) |
| `POST /dev/reset` | Forget everything |
| `GET /dev/login`, `/dev/logout` | Toggle an identified visitor |
