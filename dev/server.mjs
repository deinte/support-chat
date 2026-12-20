#!/usr/bin/env node
// Dependency-free mock of the support-chat backend, for developing and reviewing the
// widget without PHP. It implements the widget endpoints from docs/architecture.md in
// memory and serves a demo page per host-page case.
//
//   node packages/support-chat/dev/server.mjs        (PORT=4800 by default)
//
// Dev controls (also on the demo page): POST /dev/reply {body}, /dev/slack {fail},
// /dev/availability {value}, /dev/age {seconds}, /dev/close, /dev/reset; GET /dev/state.

import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { randomBytes } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const here = dirname(fileURLToPath(import.meta.url));
const pkg = join(here, '..');
const PORT = Number(process.env.PORT || 4800);
let CSRF = randomBytes(20).toString('hex');
const PREFIX = '/support-chat';
const LIMITS = { message_length: 2000, per_minute: 6, duplicate_seconds: 30 };
const FALLBACK_EMAIL = 'hello@example.com';

/* ------------------------------------------------------------------ state */

let state;
function reset() {
    state = { slackFail: false, csrfBroken: false, csrfOmit: false, availability: 'online', conversations: [], nextMessageId: 1, sent: new Map(), proactive: [] };
}
reset();

const now = () => new Date();
const iso = (date) => date.toISOString();
const ulid = () => '01J' + randomBytes(12).toString('hex').toUpperCase().slice(0, 23);

function visitorKey(req) {
    const cookies = parseCookies(req);
    if (cookies.demo_user === '1') return { key: 'user:1', identified: true, token: null };
    return { key: cookies.sc_visitor ? 'visitor:' + cookies.sc_visitor : null, identified: false, token: cookies.sc_visitor || null };
}

function currentConversation(key) {
    if (!key) return null;
    return [...state.conversations].reverse().find((c) => c.key === key && c.status !== 'closed') || null;
}

function present(conversation, identified) {
    const staffTimes = conversation.messages.filter((m) => m.author === 'staff').map((m) => m.created_at.getTime());
    const lastStaff = staffTimes.length ? Math.max(...staffTimes) : 0;
    const waiting = conversation.messages.filter((m) => m.author === 'visitor' && m.created_at.getTime() > lastStaff);
    return {
        id: conversation.id,
        status: conversation.status,
        email_known: Boolean(conversation.email) || identified,
        awaiting_reply_since: waiting.length ? iso(waiting[0].created_at) : null,
    };
}

const presentMessage = (m) => ({ id: m.id, author: m.author, body: m.body, created_at: iso(m.created_at) });

function unread(conversation) {
    const read = conversation.lastReadAt ? conversation.lastReadAt.getTime() : 0;
    return conversation.messages.filter((m) => m.author === 'staff' && m.created_at.getTime() > read).length;
}

/* ------------------------------------------------------------------ http helpers */

function parseCookies(req) {
    return Object.fromEntries(
        (req.headers.cookie || '')
            .split(';')
            .map((part) => part.trim().split('='))
            .filter(([k]) => k)
            .map(([k, ...v]) => [k, decodeURIComponent(v.join('='))]),
    );
}

function send(res, status, body, headers = {}) {
    const isJson = body !== null && typeof body === 'object' && !Buffer.isBuffer(body);
    res.writeHead(status, {
        'Cache-Control': 'no-store',
        ...(isJson ? { 'Content-Type': 'application/json; charset=utf-8' } : {}),
        ...headers,
    });
    res.end(status === 204 ? undefined : isJson ? JSON.stringify(body) : body);
}

async function readJson(req) {
    let raw = '';
    for await (const chunk of req) raw += chunk;
    try {
        return raw ? JSON.parse(raw) : {};
    } catch {
        return {};
    }
}

const validEmail = (email) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email);

/* ------------------------------------------------------------------ widget endpoints */

async function widgetApi(req, res, url) {
    const path = url.pathname.slice(PREFIX.length);
    const visitor = visitorKey(req);

    if (req.method !== 'GET' && (state.csrfBroken || req.headers['x-csrf-token'] !== CSRF)) {
        return send(res, 419, { message: 'CSRF token mismatch.' });
    }

    if (req.method === 'GET' && path === '/conversation') {
        const conversation = currentConversation(visitor.key);
        const base = { availability: state.availability, server_time: iso(now()), ...(state.csrfOmit ? {} : { csrf: CSRF }) };
        if (!conversation) return send(res, 200, { conversation: null, messages: [], unread: 0, ...base });
        conversation.lastSeenAt = now();
        const after = Number(url.searchParams.get('after') || 0);
        return send(res, 200, {
            conversation: present(conversation, visitor.identified),
            messages: conversation.messages.filter((m) => m.id > after).map(presentMessage),
            unread: unread(conversation),
            ...base,
        });
    }

    if (req.method === 'POST' && path === '/messages') {
        const input = await readJson(req);
        if (input.website) {
            return send(res, 201, {
                conversation: null,
                message: { id: 0, author: 'visitor', body: String(input.body || ''), created_at: iso(now()) },
            });
        }
        const body = String(input.body ?? '').replace(/[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/g, '').trim();
        const errors = {};
        if (!body) errors.body = ['Typ eerst je bericht.'];
        else if (body.length > LIMITS.message_length) errors.body = [`Je bericht mag maximaal ${LIMITS.message_length} tekens lang zijn.`];
        if (input.email !== undefined && input.email !== '' && !validEmail(String(input.email))) errors.email = ['Dat e-mailadres lijkt niet te kloppen.'];
        if (Object.keys(errors).length) return send(res, 422, { message: Object.values(errors)[0][0], errors });

        const token = visitor.token || randomBytes(32).toString('hex');
        const key = visitor.identified ? visitor.key : 'visitor:' + token;
        const sent = (state.sent.get(key) || []).filter((t) => Date.now() - t < 60_000);
        if (sent.length >= LIMITS.per_minute) return send(res, 429, { message: 'Even rustig aan: wacht een minuutje voor je een nieuw bericht stuurt.' });

        let conversation = currentConversation(key);
        const duplicate = conversation?.messages.find(
            (m) => m.author === 'visitor' && m.body === body && Date.now() - m.created_at.getTime() < LIMITS.duplicate_seconds * 1000,
        );
        if (duplicate) return send(res, 200, { conversation: present(conversation, visitor.identified), message: presentMessage(duplicate) });

        if (state.slackFail) {
            // Nothing is kept: the contract removes the message and a conversation made for it.
            return send(res, 502, {
                message: 'Je bericht kwam niet aan. Probeer het zo meteen opnieuw of mail ons rechtstreeks.',
                fallback_email: FALLBACK_EMAIL,
            });
        }

        if (!conversation) {
            conversation = { id: ulid(), key, status: 'open', email: null, messages: [], lastReadAt: null, lastSeenAt: now(), createdAt: now() };
            state.conversations.push(conversation);
        }
        if (input.email) conversation.email = String(input.email);
        const message = { id: state.nextMessageId++, author: 'visitor', body, created_at: now() };
        conversation.messages.push(message);
        conversation.status = 'open';
        state.sent.set(key, [...sent, Date.now()]);
        console.log(`[slack] ${conversation.id.slice(0, 8)} visitor: ${body}`);

        const headers = visitor.token || visitor.identified ? {} : { 'Set-Cookie': `sc_visitor=${token}; Path=/; HttpOnly; SameSite=Lax` };
        return send(res, 201, { conversation: present(conversation, visitor.identified), message: presentMessage(message) }, headers);
    }

    if (req.method === 'POST' && path === '/read') {
        const conversation = currentConversation(visitor.key);
        if (conversation) conversation.lastReadAt = now();
        return send(res, 204, null);
    }

    if (req.method === 'POST' && path === '/email') {
        const input = await readJson(req);
        const email = String(input.email || '').trim();
        if (!validEmail(email)) return send(res, 422, { message: 'Dat e-mailadres lijkt niet te kloppen.', errors: { email: ['Dat e-mailadres lijkt niet te kloppen.'] } });
        const conversation = currentConversation(visitor.key);
        if (!conversation) return send(res, 404, { message: 'Not found.' });
        conversation.email = email;
        return send(res, 200, { conversation: present(conversation, visitor.identified) });
    }

    if (req.method === 'POST' && path === '/proactive') {
        const input = await readJson(req);
        if (visitor.identified) state.proactive.push({ key: input.key, action: input.action, at: iso(now()) });
        return send(res, 204, null);
    }

    if (req.method === 'GET' && path.startsWith('/assets/')) {
        const file = path.slice('/assets/'.length);
        const map = { 'widget.js': ['resources/js/widget.js', 'text/javascript'], 'widget.css': ['resources/css/widget.css', 'text/css'] };
        if (!map[file]) return send(res, 404, 'Not found');
        return send(res, 200, await readFile(join(pkg, map[file][0])), { 'Content-Type': map[file][1] + '; charset=utf-8' });
    }

    return send(res, 404, { message: 'Not found.' });
}

/* ------------------------------------------------------------------ dev controls */

async function devApi(req, res, url) {
    const path = url.pathname.slice('/dev'.length);
    const input = req.method === 'POST' ? await readJson(req) : {};
    const latest = () => [...state.conversations].reverse().find((c) => c.status !== 'closed');

    if (path === '/avatar.svg') {
        return send(res, 200, await readFile(join(here, 'avatar.svg')), { 'Content-Type': 'image/svg+xml' });
    }
    if (path === '/state') return send(res, 200, { ...state, sent: undefined });
    if (path === '/reset') {
        reset();
        return send(res, 204, null);
    }
    if (path === '/slack') {
        state.slackFail = Boolean(input.fail);
        return send(res, 200, { slackFail: state.slackFail });
    }
    if (path === '/csrf') {
        // expire: rotate the token, as when the session lifetime passes; the page's token
        // now gets 419 until the widget picks up the new one from GET conversation.
        // broken: every POST answers 419, so recovery fails too. omit: GET conversation
        // leaves out the csrf field.
        if (input.expire) CSRF = randomBytes(20).toString('hex');
        if ('broken' in input) state.csrfBroken = Boolean(input.broken);
        if ('omit' in input) state.csrfOmit = Boolean(input.omit);
        return send(res, 200, { broken: state.csrfBroken, omit: state.csrfOmit });
    }
    if (path === '/availability') {
        state.availability = ['online', 'away', 'unknown'].includes(input.value) ? input.value : 'unknown';
        return send(res, 200, { availability: state.availability });
    }
    const conversation = latest();
    if (!conversation) return send(res, 409, { message: 'Nog geen gesprek: stuur eerst een bericht vanuit de widget.' });
    if (path === '/reply') {
        const body = String(input.body || '').trim() || 'Hoi! Goed dat je het vraagt.';
        conversation.messages.push({ id: state.nextMessageId++, author: 'staff', body, created_at: now() });
        conversation.status = 'waiting';
        return send(res, 200, { ok: true });
    }
    if (path === '/age') {
        const shift = Number(input.seconds || 360) * 1000;
        for (const m of conversation.messages) m.created_at = new Date(m.created_at.getTime() - shift);
        return send(res, 200, { ok: true });
    }
    if (path === '/close') {
        conversation.status = 'closed';
        return send(res, 200, { ok: true });
    }
    return send(res, 404, { message: 'Not found.' });
}

/* ------------------------------------------------------------------ demo pages */

// What the server resolves per page before rendering: position offsets, avoid
// selectors and the triggers that match this route (docs: "Widget").
const PAGES = {
    '/': { title: 'Home', avoid: [], triggers: [] },
    '/prijzen': {
        title: 'Afrekenen',
        avoid: ['[data-checkout-bar]'],
        triggers: [
            {
                key: 'checkout-doubt',
                routes: ['checkout.*'],
                paths: ['prijzen'],
                after_seconds: Number(process.env.TEASER_AFTER || 8),
                idle_seconds: 45,
                audience: 'all',
                message: 'Twijfel je tussen Basic en Premium? Ik help je graag.',
            },
        ],
    },
    '/onboarding': { title: 'Onboarding', avoid: ['[data-wizard-bar]'], triggers: [] },
    '/evenement': { title: 'Evenement', avoid: ['[data-bottom-nav]'], triggers: [] },
    '/gasten': { title: 'Gasten', avoid: ['[data-bottom-nav]', '[data-guests-fab]'], triggers: [] },
    '/berichten': { title: 'Berichten', avoid: [], triggers: [] },
};

function bootstrap(page, req, url) {
    const visitor = visitorKey(req);
    const conversation = currentConversation(visitor.key);
    return {
        endpoints: {
            conversation: `${PREFIX}/conversation`,
            messages: `${PREFIX}/messages`,
            read: `${PREFIX}/read`,
            email: `${PREFIX}/email`,
            proactive: `${PREFIX}/proactive`,
        },
        csrf: CSRF,
        stylesheet: `${PREFIX}/assets/widget.css`,
        agent: { name: 'Sam', role: 'Support', avatar: '/dev/avatar.svg' },
        availability: state.availability,
        identified: visitor.identified,
        has_conversation: Boolean(conversation),
        unread: conversation ? unread(conversation) : 0,
        copy: {
            bubble_label: 'Vragen? Stuur Sam een berichtje 👋',
            greeting: 'Hoi! Ik ben Sam, ik heb dit product gebouwd. Waarmee kan ik je helpen?',
            online: 'Online',
            away: 'Even weg',
            close: 'Sluiten',
            placeholder: 'Typ je vraag…',
            send: 'Versturen',
            you: 'Jij',
            unread: ':count ongelezen',
            email_label: 'Je e-mailadres (niet verplicht)',
            email_placeholder: 'naam@voorbeeld.be',
            email_hint: 'Zo krijg je mijn antwoord ook als je deze pagina sluit.',
            email_save: 'Bewaar',
            email_saved: 'We antwoorden zo snel mogelijk. Duurt het toch wat langer, dan krijg je ons antwoord per mail.',
            reply_time_notice: 'Sam antwoordt meestal binnen een paar uur, we mailen je',
            reply_time_notice_no_email: 'Sam antwoordt meestal binnen een paar uur. Laat je e-mailadres achter, dan mailen we je het antwoord.',
            privacy_note: 'Je bericht komt rechtstreeks bij Sam terecht.',
            privacy_link: 'Privacy',
            error_generic: 'Er ging iets mis. Probeer het zo meteen opnieuw.',
            retry: 'Opnieuw proberen',
            dismiss: 'Verbergen',
            quick_replies_label: 'Snelle vragen',
            closed_notice: 'Dit gesprek is afgesloten. Stuur gerust een nieuw bericht.',
        },
        quick_replies: ['Hoe deel ik mijn uitnodiging?', 'Kan ik later nog aanpassen?', 'Andere vraag'],
        privacy_url: '/privacy',
        limits: { message_length: LIMITS.message_length },
        timing: {
            reply_window_seconds: Number(process.env.REPLY_WINDOW || 300),
            poll_seconds: 4,
            poll_idle_seconds: 20,
            poll_max_seconds: 60,
        },
        broadcast: { enabled: false, channel_prefix: 'support-chat.' },
        position: { side: 20, bottom: 20, bottom_mobile: 16, avoid: page.avoid },
        proactive: { session_max: 1, cooldown_hours: 24, dismiss_days: 30, triggers: page.triggers },
        open: url.searchParams.get('support-chat') === 'open',
    };
}

// The host's brand, as the Blade component would render the `theme` config.
const THEME = {
    font: "'Outfit', ui-sans-serif, system-ui, sans-serif",
    text: '#4A1F3D',
    'text-muted': '#7B4C6B',
    canvas: '#FBEFEA',
    surface: '#FFFFFF',
    border: 'rgba(74, 31, 61, 0.1)',
    'border-strong': 'rgba(74, 31, 61, 0.25)',
    primary: '#4A1F3D',
    'primary-hover': '#613854',
    'on-primary': '#FFFFFF',
    accent: '#FFB08A',
    'on-accent': '#4A1F3D',
    highlight: '#C43E6B',
    'on-highlight': '#FFFFFF',
    focus: '#C43E6B',
    online: '#2E7D5B',
    away: '#9A6B12',
    error: '#B3261E',
    radius: '20px',
    'radius-message': '18px',
    'radius-button': '999px',
    'radius-field': '14px',
    shadow: '0 1px 2px #4a1f3d14, 0 12px 32px #4a1f3d1a',
    scrim: 'rgba(74, 31, 61, 0.4)',
    z: '45',
};

const escapeHtml = (value) => String(value).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

async function demoPage(req, res, url) {
    const page = PAGES[url.pathname];
    const shell = await readFile(join(here, 'index.html'), 'utf8');
    const content = await readFile(join(here, 'pages', url.pathname === '/' ? 'home.html' : url.pathname.slice(1) + '.html'), 'utf8');
    const config = JSON.stringify(bootstrap(page, req, url)).replace(/</g, '\\u003c');
    const style = Object.entries(THEME)
        .map(([name, value]) => `--sc-${name}: ${value}`)
        .join('; ');
    const identified = visitorKey(req).identified;
    const html = shell
        .replaceAll('{{TITLE}}', escapeHtml(page.title))
        .replace('{{CONTENT}}', content)
        .replace('{{USER}}', identified ? 'Ingelogd als demo-gebruiker' : 'Anonieme bezoeker')
        .replace('{{WIDGET}}', `<div data-support-chat style="${escapeHtml(style)}"><script type="application/json" data-support-chat-config>${config}</script></div>\n<script src="${PREFIX}/assets/widget.js" defer></script>`);
    send(res, 200, html, { 'Content-Type': 'text/html; charset=utf-8' });
}

/* ------------------------------------------------------------------ router */

createServer(async (req, res) => {
    const url = new URL(req.url, `http://${req.headers.host || 'localhost'}`);
    try {
        if (url.pathname.startsWith(PREFIX + '/')) return await widgetApi(req, res, url);
        if (url.pathname === '/dev/login' || url.pathname === '/dev/logout') {
            const cookie = url.pathname === '/dev/login' ? 'demo_user=1; Path=/' : 'demo_user=; Path=/; Max-Age=0';
            return send(res, 302, '', { 'Set-Cookie': cookie, Location: url.searchParams.get('to') || '/' });
        }
        if (url.pathname.startsWith('/dev/')) return await devApi(req, res, url);
        if (PAGES[url.pathname]) return await demoPage(req, res, url);
        if (url.pathname === '/privacy') return send(res, 200, '<p>Privacyverklaring (demo).</p>', { 'Content-Type': 'text/html; charset=utf-8' });
        return send(res, 404, 'Not found');
    } catch (error) {
        console.error(error);
        return send(res, 500, { message: 'Server error.' });
    }
}).listen(PORT, () => {
    console.log(`support-chat demo on http://localhost:${PORT}`);
});
