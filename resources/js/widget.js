/*
 * Support chat widget. Plain ES2020, no dependencies, no build step.
 *
 * The contract lives in packages/support-chat/docs/architecture.md ("Widget"). In short:
 * the page carries one `[data-support-chat]` root element with a JSON bootstrap
 * (`script[data-support-chat-config]`). The widget renders everything inside a shadow
 * root on that element, so host styles cannot reach in and widget styles cannot leak
 * out. It contains no copy of its own: every visible string comes from the payload.
 *
 * The script may be evaluated more than once (Livewire `wire:navigate` re-runs body
 * scripts). Only the first evaluation initialises; later ones just re-mount.
 *
 * With `deferred: true` the bootstrap carries nothing about the visitor or the page, so
 * the markup can sit on response-cached and edge-cached pages. The widget then asks
 * `endpoints.boot` for that part, and again after every client-side navigation
 * (Inertia's `inertia:navigate`, `popstate`, or a `support-chat:navigate` event).
 */
(() => {
    'use strict';

    const existing = window.SupportChat;
    if (existing && typeof existing.__mount === 'function') {
        existing.__mount();
        return;
    }

    const ROOT_SELECTOR = '[data-support-chat]';
    const CONFIG_SELECTOR = 'script[data-support-chat-config]';
    const MOBILE_QUERY = '(max-width: 639.98px)';
    // Buttons and fields the bubble never covers once they come to rest (see place()).
    const CONTROLS = 'button, input:not([type="hidden"]), select, textarea, [role="button"], [contenteditable="true"]';
    const STORAGE_PREFIX = 'support-chat:';
    const SVG_NS = 'http://www.w3.org/2000/svg';
    const URL_PATTERN = /\bhttps?:\/\/[^\s<>"']+/gi;
    const EMAIL_SAVED_MS = 6000;
    const ICONS = {
        close: 'M6 6l12 12M18 6 6 18',
        send: 'M12 19V5M5.5 11.5 12 5l6.5 6.5',
        chat: 'M4 6.5A2.5 2.5 0 0 1 6.5 4h11A2.5 2.5 0 0 1 20 6.5v7a2.5 2.5 0 0 1-2.5 2.5H9l-4.2 3.4A.5.5 0 0 1 4 19V6.5Z',
        alert: 'M12 8v5M12 16.5v.01',
    };

    /* ------------------------------------------------------------------ storage */

    const storage = (area) => ({
        get(key) {
            try {
                return window[area].getItem(STORAGE_PREFIX + key);
            } catch {
                return null;
            }
        },
        set(key, value) {
            try {
                window[area].setItem(STORAGE_PREFIX + key, String(value));
            } catch {
                /* blocked storage: state lasts for this page view only */
            }
        },
        del(key) {
            try {
                window[area].removeItem(STORAGE_PREFIX + key);
            } catch {
                /* ignore */
            }
        },
    });
    const session = storage('sessionStorage'); // tab session: draft, open panel, trigger clocks
    const local = storage('localStorage'); // dismissed triggers and the cooldown

    /* ------------------------------------------------------------------ state */

    const S = {
        cfg: null,
        raw: null, // the bootstrap as parsed, merged with each boot answer
        bootedUrl: '',
        bootSeq: 0,
        root: null,
        el: null,
        conversation: null,
        fetched: false,
        messages: [],
        unread: 0,
        availability: 'unknown',
        offset: 0, // server clock minus local clock
        open: false,
        opener: null,
        focusInside: false,
        sending: false,
        pending: null,
        error: null,
        emailKnown: false,
        emailSavedAt: 0,
        emailError: '',
        greeting: session.get('greeting'),
        teaser: null,
        pollTimer: 0,
        pollInterval: 0,
        inflight: null,
        echo: null,
        echoScript: null,
        sheets: null, // constructable copies of the stylesheets, for flash-free re-mounts
        nodes: new Map(),
        bottomPx: '',
    };

    // Page activity, for the proactive trigger rules.
    const activity = {
        pointerDown: false,
        lastClick: -Infinity,
        lastSubmit: -Infinity,
        lastTyping: -Infinity,
        lastInput: Date.now(),
    };

    /* ------------------------------------------------------------------ helpers */

    function h(tag, props = {}, ...children) {
        const node = document.createElement(tag);
        for (const [key, value] of Object.entries(props)) {
            if (value === null || value === undefined || value === false) continue;
            if (key === 'class') node.className = value;
            else if (key === 'text') node.textContent = value;
            else if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
            else node.setAttribute(key, value === true ? '' : String(value));
        }
        for (const child of children.flat()) {
            if (child !== null && child !== undefined && child !== false) node.append(child);
        }
        return node;
    }

    function icon(name) {
        const svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        const path = document.createElementNS(SVG_NS, 'path');
        path.setAttribute('d', ICONS[name]);
        svg.append(path);
        return svg;
    }

    function copy(key, vars) {
        const raw = S.cfg && typeof S.cfg.copy[key] === 'string' ? S.cfg.copy[key] : '';
        if (!vars) return raw;
        return Object.entries(vars).reduce((text, [name, value]) => text.split(':' + name).join(String(value)), raw);
    }

    const isObject = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);
    const text = (value) => (typeof value === 'string' ? value : '');
    const number = (value, fallback) => (value !== null && value !== '' && Number.isFinite(Number(value)) ? Number(value) : fallback);
    const list = (value) => (Array.isArray(value) ? value : []);
    const serverNow = () => Date.now() + S.offset;
    const isMobile = () => window.matchMedia(MOBILE_QUERY).matches;

    function normalize(raw) {
        const c = isObject(raw) ? raw : {};
        const timing = isObject(c.timing) ? c.timing : {};
        const position = isObject(c.position) ? c.position : {};
        const proactive = isObject(c.proactive) ? c.proactive : {};
        const broadcast = isObject(c.broadcast) ? c.broadcast : {};
        const limits = isObject(c.limits) ? c.limits : {};
        const agent = isObject(c.agent) ? c.agent : {};

        return {
            endpoints: isObject(c.endpoints) ? c.endpoints : {},
            csrf: text(c.csrf),
            stylesheet: text(c.stylesheet),
            stylesheets: list(c.stylesheets).map(text).filter(Boolean),
            agent: { name: text(agent.name), role: text(agent.role), avatar: text(agent.avatar) },
            availability: text(c.availability) || 'unknown',
            identified: c.identified === true,
            hasConversation: c.has_conversation === true,
            unread: Math.max(0, number(c.unread, 0)),
            copy: isObject(c.copy) ? c.copy : {},
            quickReplies: list(c.quick_replies).filter((reply) => typeof reply === 'string' && reply.trim() !== ''),
            privacyUrl: text(c.privacy_url),
            maxLength: number(limits.message_length, 2000),
            timing: {
                window: number(timing.reply_window_seconds, 300),
                fast: Math.max(1, number(timing.poll_seconds, 4)),
                idle: Math.max(1, number(timing.poll_idle_seconds, 20)),
                max: Math.max(1, number(timing.poll_max_seconds, 60)),
                presence: Math.max(1, number(timing.presence_seconds, 45)),
            },
            broadcast: {
                enabled: broadcast.enabled === true,
                prefix: text(broadcast.channel_prefix),
                script: text(broadcast.script),
            },
            position: {
                side: number(position.side, 20),
                bottom: number(position.bottom, 20),
                bottomMobile: number(position.bottom_mobile, 16),
                // [data-support-chat-avoid] always counts, so a page can mark its own bar.
                avoid: [...new Set(['[data-support-chat-avoid]', ...list(position.avoid).filter((selector) => typeof selector === 'string' && selector.trim() !== '')])],
            },
            proactive: {
                sessionMax: number(proactive.session_max, 1),
                cooldownHours: number(proactive.cooldown_hours, 24),
                dismissDays: number(proactive.dismiss_days, 30),
                triggers: list(proactive.triggers).filter(
                    (trigger) => isObject(trigger) && typeof trigger.key === 'string' && text(trigger.message) !== '',
                ),
            },
            open: c.open === true,
            deferred: c.deferred === true,
            visible: c.visible !== false,
        };
    }

    function hasConversation() {
        if (S.conversation) return S.conversation.status !== 'closed';
        return !S.fetched && S.cfg !== null && S.cfg.hasConversation;
    }

    function awaitingSince() {
        const since = S.conversation && S.conversation.awaiting_reply_since;
        const time = since ? Date.parse(since) : NaN;
        return Number.isNaN(time) ? null : time;
    }

    // The saved line promises a mail for the answer still to come, so it stays only while a
    // reply is awaited. Saved with nothing awaited, it confirms the save for a moment.
    function markEmailSaved() {
        S.emailKnown = true;
        S.emailSavedAt = Date.now();
        window.setTimeout(render, EMAIL_SAVED_MS + 50);
    }

    function emailSavedShown() {
        if (!S.emailSavedAt) return false;
        if (awaitingSince() !== null || Date.now() - S.emailSavedAt < EMAIL_SAVED_MS) return true;
        S.emailSavedAt = 0; // answered: one confirmation per save
        return false;
    }

    function replyOverdue() {
        const since = awaitingSince();
        return since !== null && serverNow() - since >= S.cfg.timing.window * 1000;
    }

    function formatTime(iso) {
        const date = new Date(iso);
        if (Number.isNaN(date.getTime())) return '';
        const locale = document.documentElement.lang || undefined;
        const time = date.toLocaleTimeString(locale, { hour: '2-digit', minute: '2-digit' });
        if (date.toDateString() === new Date().toDateString()) return time;
        return date.toLocaleDateString(locale, { day: 'numeric', month: 'short' }) + ' ' + time;
    }

    function initials(name) {
        return name
            .trim()
            .split(/\s+/)
            .filter(Boolean)
            .slice(0, 2)
            .map((word) => Array.from(word)[0])
            .join('')
            .toUpperCase();
    }

    // http(s) URLs become anchors; everything else is a text node. Never innerHTML.
    function appendLinkified(node, body) {
        let last = 0;
        let match;
        URL_PATTERN.lastIndex = 0;
        while ((match = URL_PATTERN.exec(body)) !== null) {
            let url = match[0];
            const trailing = /[.,!?;:)\]'"]+$/.exec(url);
            if (trailing) url = url.slice(0, -trailing[0].length);
            if (match.index > last) node.append(body.slice(last, match.index));
            node.append(h('a', { href: url, target: '_blank', rel: 'noopener noreferrer nofollow', text: url }));
            last = match.index + url.length;
            URL_PATTERN.lastIndex = last;
        }
        if (last < body.length) node.append(body.slice(last));
    }

    /* ------------------------------------------------------------------ http */

    // A 419 means the session (and with it the CSRF token) expired while the page stayed
    // open. Fetch a fresh token from GET conversation and repeat the request once.
    async function api(method, url, body) {
        const response = await request(method, url, body);
        if (response.status !== 419 || method === 'GET') return response;
        return (await renewCsrf()) ? request(method, url, body) : response;
    }

    async function renewCsrf() {
        const response = await request('GET', S.cfg.endpoints.conversation);
        const token = response.ok && isObject(response.data) ? text(response.data.csrf) : '';
        if (token) S.cfg.csrf = token;
        return token !== '';
    }

    async function request(method, url, body) {
        if (!url) return { ok: false, status: 0, data: null };
        const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
        if (method !== 'GET') headers['X-CSRF-TOKEN'] = S.cfg.csrf;
        if (body !== undefined) headers['Content-Type'] = 'application/json';
        try {
            const response = await fetch(url, {
                method,
                headers,
                credentials: 'same-origin',
                body: body === undefined ? undefined : JSON.stringify(body),
            });
            let data = null;
            if (response.status !== 204) {
                try {
                    data = await response.json();
                } catch {
                    data = null;
                }
            }
            return { ok: response.ok, status: response.status, data };
        } catch {
            return { ok: false, status: 0, data: null };
        }
    }

    // Only the package's own calm messages are shown (422, 429, 502); anything else,
    // including network errors, 419 and 500, gets the generic copy. Never a raw body.
    function errorFrom(response) {
        const data = isObject(response.data) ? response.data : {};
        let message = '';
        if ([422, 429, 502].includes(response.status)) {
            message = text(data.message);
            if (response.status === 422 && isObject(data.errors)) {
                const first = Object.values(data.errors).find((messages) => Array.isArray(messages) && typeof messages[0] === 'string');
                if (first) message = first[0];
            }
        }
        const fallback = response.status === 502 && /^[^\s@<>]+@[^\s@<>]+$/.test(text(data.fallback_email)) ? data.fallback_email : '';
        return { message: (message || copy('error_generic')).slice(0, 400), fallback };
    }

    /* ------------------------------------------------------------------ conversation */

    function adoptConversation(conversation) {
        if (!isObject(conversation)) return;
        if (S.conversation && S.conversation.id !== conversation.id) {
            S.messages = [];
        }
        S.conversation = conversation;
        S.emailKnown = conversation.email_known === true;
    }

    function mergeMessages(incoming) {
        for (const message of incoming) {
            if (!isObject(message) || typeof message.body !== 'string') continue;
            const known = S.messages.find((existing) => existing.id === message.id);
            if (known) {
                // A reply can be mailed after the widget first saw it.
                known.mailed_at = message.mailed_at;
                continue;
            }
            S.messages.push(message);
        }
        S.messages.sort((a, b) => (typeof a.id === 'number' && typeof b.id === 'number' ? a.id - b.id : 0));
    }

    function lastMessageId() {
        return S.messages.reduce((max, message) => (typeof message.id === 'number' && message.id > max ? message.id : max), 0);
    }

    function signature() {
        const c = S.conversation;
        return c ? [c.id, c.status, c.awaiting_reply_since, c.email_known, lastMessageId()].join('|') : '';
    }

    async function refresh() {
        if (!S.cfg || !S.cfg.endpoints.conversation) return false;
        if (S.inflight) return S.inflight;

        S.inflight = (async () => {
            let url = S.cfg.endpoints.conversation;
            const after = S.conversation ? lastMessageId() : 0;
            if (after) url += (url.includes('?') ? '&' : '?') + 'after=' + encodeURIComponent(after);

            const response = await api('GET', url);
            if (!response.ok || !isObject(response.data)) return false;

            const data = response.data;
            const before = signature();
            const serverTime = Date.parse(text(data.server_time));
            if (!Number.isNaN(serverTime)) S.offset = serverTime - Date.now();
            if (typeof data.availability === 'string') S.availability = data.availability;
            if (text(data.csrf)) S.cfg.csrf = data.csrf;
            S.fetched = true;

            if (!isObject(data.conversation)) {
                // Closed conversations are no longer returned. Keep one that closed while
                // mounted on screen with the closed notice; the next message starts anew.
                if (S.conversation && S.messages.length) {
                    S.conversation = { ...S.conversation, status: 'closed', awaiting_reply_since: null };
                } else {
                    S.conversation = null;
                    S.messages = [];
                }
                S.unread = 0;
            } else {
                adoptConversation(data.conversation);
                mergeMessages(list(data.messages));
                S.unread = Math.max(0, number(data.unread, 0));
            }

            if (S.open && !document.hidden && S.unread > 0) markRead();
            render();
            syncEcho();
            return signature() !== before;
        })();

        try {
            return await S.inflight;
        } finally {
            S.inflight = null;
        }
    }

    function markRead() {
        if (!S.conversation || S.unread === 0) return;
        S.unread = 0;
        api('POST', S.cfg.endpoints.read, {});
        render();
    }

    async function send(value, fromComposer = false) {
        const body = String(value ?? '').trim();
        if (!S.cfg || !body || S.sending) return false;

        const el = S.el;
        // An address typed in the email card but not saved goes along with the next message.
        const email = el && !S.cfg.identified && !S.emailKnown ? el.noticeEmail.value.trim() : '';

        S.sending = true;
        S.error = null;
        S.teaser = null;
        S.pending = { id: 'pending', author: 'visitor', body, created_at: new Date(serverNow()).toISOString(), pending: true };
        if (fromComposer && el) setDraft('');
        render();
        scrollToEnd();

        const payload = { body, page_url: window.location.href };
        if (email) payload.email = email;
        if (el && el.honeypot.value) payload.website = el.honeypot.value;

        const response = await api('POST', S.cfg.endpoints.messages, payload);
        S.sending = false;
        S.pending = null;

        if (response.ok && isObject(response.data) && isObject(response.data.message)) {
            const { conversation, message } = response.data;
            adoptConversation(conversation);
            mergeMessages([message.id ? message : { ...message, id: 'local-' + Date.now() }]);
            S.fetched = true;
            if (email && S.el) {
                S.el.noticeEmail.value = '';
                session.del('email');
                markEmailSaved();
            }
            render();
            scrollToEnd();
            schedulePoll(true);
            syncEcho();
            return true;
        }

        // Keep what the visitor typed so a retry is one tap away.
        S.error = errorFrom(response);
        if (S.el && S.el.input.value.trim() === '') setDraft(body);
        render();
        scrollToEnd();
        return false;
    }

    async function saveEmail() {
        const el = S.el;
        if (!el) return;
        const email = el.noticeEmail.value.trim();
        if (!email) {
            el.noticeEmail.focus();
            return;
        }
        el.noticeSave.disabled = true;
        const response = await api('POST', S.cfg.endpoints.email, { email });
        el.noticeSave.disabled = false;
        if (response.ok) {
            markEmailSaved();
            S.emailError = '';
            el.noticeEmail.value = '';
            session.del('email');
            if (S.conversation) S.conversation = { ...S.conversation, email_known: true };
            if (isObject(response.data) && isObject(response.data.conversation)) adoptConversation(response.data.conversation);
            render();
            el.input.focus({ preventScroll: true }); // the field it came from is gone
            return;
        } else {
            S.emailError = errorFrom(response).message;
        }
        render();
    }

    /* ------------------------------------------------------------------ polling and broadcasting */

    function schedulePoll(reset) {
        clearTimeout(S.pollTimer);
        S.pollTimer = 0;
        if (!S.el || !hasConversation() || document.hidden) return;

        const t = S.cfg.timing;
        // Echo delivers the nudges; the poll is then a safety net and a heartbeat that
        // keeps the visitor "present" (within presence_seconds), so replies stay live.
        // Without Echo the same holds while a reply is awaited or unread: the mail
        // fallback reads a missed heartbeat as "gone", so the back-off stops there.
        const heartbeat = Math.max(t.fast, Math.min(t.max, t.presence - 15));
        const keepPresent = awaitingSince() !== null || S.unread > 0;
        const backoff = S.open && awaitingSince() !== null && !replyOverdue() ? t.fast : S.open ? t.idle : t.max;
        const cap = S.echo ? heartbeat : keepPresent ? Math.min(backoff, heartbeat) : backoff;
        if (reset || !S.pollInterval) S.pollInterval = t.fast;
        const delay = S.echo ? heartbeat : Math.min(S.pollInterval, cap);

        S.pollTimer = window.setTimeout(async () => {
            const changed = await refresh();
            S.pollInterval = changed ? t.fast : Math.min(S.pollInterval * 1.5, cap);
            schedulePoll(false);
        }, delay * 1000);
    }

    /**
     * The host's Echo bundle is only fetched once there is a conversation to listen
     * to, so pages where nobody chats never open a websocket.
     */
    function loadEcho() {
        if (S.echoScript || !S.cfg || !S.cfg.broadcast.enabled || !S.cfg.broadcast.script) return;
        const script = document.createElement('script');
        script.type = 'module';
        script.src = S.cfg.broadcast.script;
        script.addEventListener('load', () => syncEcho());
        script.addEventListener('error', () => {
            S.echoScript = null;
        });
        S.echoScript = script;
        document.head.appendChild(script);
    }

    function syncEcho() {
        if (!window.Echo && S.conversation) loadEcho();
        const echo = window.Echo;
        const wanted =
            S.cfg && S.cfg.broadcast.enabled && echo && typeof echo.channel === 'function' && S.conversation
                ? S.cfg.broadcast.prefix + S.conversation.id
                : null;
        if (S.echo === wanted) return;
        if (S.echo && echo && typeof echo.leave === 'function') {
            try {
                echo.leave(S.echo);
            } catch {
                /* ignore */
            }
        }
        S.echo = null;
        if (!wanted) return;
        try {
            echo.channel(wanted).listen('.conversation.updated', () => {
                refresh().then((changed) => schedulePoll(changed));
            });
            S.echo = wanted;
            schedulePoll(false);
        } catch {
            S.echo = null;
        }
    }

    /* ------------------------------------------------------------------ panel */

    function openPanel() {
        if (!S.el || S.open) return;
        const active = document.activeElement;
        S.opener = active && active !== document.body && active !== S.root ? active : null;
        S.open = true;
        session.set('open', '1');
        S.teaser = null;
        render();
        scrollToEnd();
        focusPanel();
        markRead();
        if (hasConversation()) refresh().then(() => schedulePoll(true));
    }

    function closePanel() {
        if (!S.open) return;
        S.open = false;
        session.del('open');
        render();
        const target = S.opener && S.opener.isConnected ? S.opener : S.el && S.el.bubble;
        if (target) target.focus({ preventScroll: true });
        S.opener = null;
        schedulePoll(false);
    }

    function toggle() {
        if (S.open) closePanel();
        else openPanel();
    }

    function focusPanel() {
        if (!S.el) return;
        // A keyboard pops up when the textarea gets focus on a phone; focus the sheet instead.
        const target = isMobile() || window.matchMedia('(pointer: coarse)').matches ? S.el.panel : S.el.input;
        target.focus({ preventScroll: true });
    }

    function focusables() {
        return Array.from(
            S.el.panel.querySelectorAll('a[href], button:not([disabled]), textarea:not([disabled]), input:not([disabled]):not([tabindex="-1"])'),
        ).filter((node) => node.getClientRects().length > 0);
    }

    function trapFocus(event) {
        if (!S.open || event.key !== 'Tab' || !S.el) return;
        const items = focusables();
        if (items.length === 0) return;
        const index = items.indexOf(S.root.shadowRoot.activeElement);
        if (event.shiftKey && index <= 0) {
            event.preventDefault();
            items[items.length - 1].focus();
        } else if (!event.shiftKey && (index === -1 || index === items.length - 1)) {
            event.preventDefault();
            items[0].focus();
        }
    }

    function setDraft(value) {
        if (!S.el) return;
        S.el.input.value = value;
        if (value) session.set('draft', value);
        else session.del('draft');
        autosize();
    }

    function autosize() {
        const input = S.el && S.el.input;
        if (!input) return;
        input.style.height = 'auto';
        input.style.height = Math.min(input.scrollHeight + 3, 132) + 'px';
    }

    function scrollToEnd() {
        const scroller = S.el && S.el.scroller;
        if (scroller) scroller.scrollTop = scroller.scrollHeight;
    }

    /* ------------------------------------------------------------------ proactive teaser */

    function proactiveTick() {
        const p = S.cfg.proactive;
        if (S.teaser || p.triggers.length === 0) return;

        const now = Date.now();
        if (
            S.open ||
            hasConversation() ||
            document.hidden ||
            activity.pointerDown ||
            now - activity.lastClick < 2000 ||
            now - activity.lastSubmit < 2000 ||
            now - activity.lastTyping < 5000
        ) {
            return; // blocked: try again on the next tick
        }
        if (number(session.get('p:shown'), 0) >= p.sessionMax) return;
        if (number(local.get('p:cooldown'), 0) > now) return;

        for (const trigger of p.triggers) {
            if (!audienceAllows(trigger) || isDismissed(trigger.key)) continue;
            const first = number(session.get('p:first:' + trigger.key), now);
            const after = trigger.after_seconds === null || trigger.after_seconds === undefined ? null : number(trigger.after_seconds, null);
            const idle = trigger.idle_seconds === null || trigger.idle_seconds === undefined ? null : number(trigger.idle_seconds, null);
            if ((after !== null && now - first >= after * 1000) || (idle !== null && now - activity.lastInput >= idle * 1000)) {
                showTeaser(trigger);
                return;
            }
        }
    }

    function audienceAllows(trigger) {
        if (trigger.audience === 'guest') return !S.cfg.identified;
        if (trigger.audience === 'auth') return S.cfg.identified;
        return true;
    }

    function isDismissed(key) {
        const until = number(local.get('p:dismissed:' + key), 0);
        if (until && until <= Date.now()) local.del('p:dismissed:' + key);
        return until > Date.now();
    }

    function recordProactive(key, action) {
        if (S.cfg.identified) api('POST', S.cfg.endpoints.proactive, { key, action });
    }

    function showTeaser(trigger) {
        S.teaser = trigger;
        session.set('p:shown', number(session.get('p:shown'), 0) + 1);
        local.set('p:cooldown', Date.now() + S.cfg.proactive.cooldownHours * 3600 * 1000);
        recordProactive(trigger.key, 'shown');
        render();
    }

    function dismissTeaser() {
        const trigger = S.teaser;
        if (!trigger) return;
        local.set('p:dismissed:' + trigger.key, Date.now() + S.cfg.proactive.dismissDays * 86400 * 1000);
        recordProactive(trigger.key, 'dismissed');
        S.teaser = null;
        render();
        if (S.el) S.el.bubble.focus({ preventScroll: true });
    }

    function acceptTeaser() {
        const trigger = S.teaser;
        if (!trigger) return;
        S.greeting = trigger.message;
        session.set('greeting', trigger.message);
        recordProactive(trigger.key, 'accepted');
        S.teaser = null;
        openPanel();
    }

    /* ------------------------------------------------------------------ placement */

    function place() {
        const el = S.el;
        if (!el || el.wrap.hidden) return;
        const pos = S.cfg.position;
        el.wrap.style.setProperty('--sc-side', pos.side + 'px');

        const bubble = el.bubble.getBoundingClientRect();
        if (bubble.width === 0) return; // hidden under the open sheet

        const viewport = window.innerHeight;
        const size = bubble.height;
        const gap = isMobile() ? pos.bottomMobile : pos.bottom;
        let bottom = gap + el.probe.offsetHeight; // offset plus env(safe-area-inset-bottom)

        // Lift above every visible avoid element and control that shares the bubble's
        // column, starting with the lowest, until the bubble's spot is free. An in-flow
        // match counts where it comes to rest once its scrollers are scrolled to the end:
        // one the visitor can scroll clear of the bubble never lifts it, one that stays
        // under it (a composer at the foot of the page) lifts it once, without jumping.
        const rects = [];
        for (const selector of [CONTROLS, ...pos.avoid]) {
            let nodes;
            try {
                nodes = document.querySelectorAll(selector);
            } catch {
                continue;
            }
            for (const node of nodes) {
                if (S.root.contains(node)) continue;
                const rect = node.getBoundingClientRect();
                if (rect.width < 1 || rect.height < 1 || rect.right <= bubble.left || rect.left >= bubble.right) continue;
                if (rect.bottom <= 0 || rect.top >= viewport) continue;
                const style = window.getComputedStyle(node);
                if (style.visibility === 'hidden' || Number(style.opacity) === 0) continue;
                const shift = marked(node) ? 0 : restingShift(node);
                rects.push(shift === 0 ? rect : { top: rect.top - shift, bottom: rect.bottom - shift });
            }
        }
        rects.sort((a, b) => b.bottom - a.bottom);
        for (let pass = 0, moved = true; moved && pass < 8; pass++) {
            moved = false;
            for (const rect of rects) {
                const top = viewport - bottom - size;
                if (rect.top < viewport - bottom && rect.bottom > top) {
                    const lifted = viewport - rect.top + gap;
                    if (lifted > bottom) {
                        bottom = lifted;
                        moved = true;
                    }
                }
            }
        }
        bottom = Math.min(bottom, viewport - size - 8);

        const px = Math.round(bottom) + 'px';
        if (px !== S.bottomPx) {
            S.bottomPx = px;
            el.wrap.style.setProperty('--sc-bottom', px);
        }
    }

    // A page marks a bar with data-support-chat-avoid when it stays put without being
    // fixed or sticky, such as a composer at the foot of a full-height layout whose
    // content scrolls inside it. Marked elements are always avoided.
    function marked(node) {
        return node.hasAttribute('data-support-chat-avoid');
    }

    // How far the node still moves up when every scroller around it, the page included, is
    // scrolled to the end. A fixed or sticky node stays where it is (0).
    function restingShift(node) {
        let shift = 0;
        for (let current = node.parentElement; current && current !== document.body && current !== document.documentElement; current = current.parentElement) {
            const style = window.getComputedStyle(current);
            if (style.position === 'fixed' || style.position === 'sticky') return 0;
            if (/auto|scroll|overlay/.test(style.overflowY)) shift += Math.max(0, current.scrollHeight - current.scrollTop - current.clientHeight);
        }
        if (/fixed|sticky/.test(window.getComputedStyle(node).position)) return 0;
        const locked = [document.documentElement, document.body].some((root) => /hidden|clip/.test(window.getComputedStyle(root).overflowY));
        const page = document.scrollingElement || document.documentElement;
        return locked ? shift : shift + Math.max(0, page.scrollHeight - window.scrollY - window.innerHeight);
    }

    function trackViewport() {
        const vv = window.visualViewport;
        if (!vv || !S.el) return;
        const keyboard = Math.max(0, Math.round(window.innerHeight - vv.height - vv.offsetTop));
        S.el.wrap.style.setProperty('--sc-kb', keyboard + 'px');
        S.el.wrap.style.setProperty('--sc-vh', Math.round(vv.height) + 'px');
    }

    /* ------------------------------------------------------------------ DOM */

    // `person` (a staff message's author) replaces the configured agent when given.
    function face(withBadge, person) {
        const agent = person || S.cfg.agent;
        const avatar = h('span', { class: 'sc-avatar' });
        const fallback = () => {
            const letters = initials(agent.name);
            avatar.replaceChildren(letters ? h('span', { text: letters }) : icon('chat'));
        };
        if (agent.avatar) {
            const img = h('img', { src: agent.avatar, alt: '', decoding: 'async' });
            img.addEventListener('error', fallback, { once: true });
            avatar.append(img);
        } else {
            fallback();
        }
        return h(
            'span',
            // `sc-face--agent` marks the team avatar (header, bubble, greeting), for host stylesheets.
            { class: person ? 'sc-face' : 'sc-face sc-face--agent', 'aria-hidden': 'true' },
            avatar,
            h('span', { class: 'sc-dot', 'data-dot': true, hidden: true }),
            withBadge ? h('span', { class: 'sc-badge', hidden: true }) : null,
        );
    }

    function build(still) {
        const root = S.root;
        const shadow = root.shadowRoot || root.attachShadow({ mode: 'open' });
        const c = S.cfg;

        const el = {};
        el.probe = h('div', { class: 'sc-probe', 'aria-hidden': 'true' });
        el.scrim = h('div', { class: 'sc-scrim', hidden: true, onclick: closePanel });

        el.teaserText = h('span', { class: 'sc-teaser-text' });
        el.teaser = h(
            'div',
            { class: 'sc-teaser', hidden: true },
            h('button', { type: 'button', class: 'sc-teaser-open', onclick: acceptTeaser }, face(false), el.teaserText),
            h('button', { type: 'button', class: 'sc-teaser-close', 'aria-label': copy('dismiss'), onclick: dismissTeaser }, icon('close')),
        );
        el.teaserLive = h('div', { class: 'sc-sr', 'aria-live': 'polite' });

        el.status = h('span', { class: 'sc-status' });
        el.role = h('span', { text: c.agent.role });
        const head = h(
            'header',
            { class: 'sc-head' },
            face(false),
            h(
                'div',
                { class: 'sc-head-text' },
                h('h2', { class: 'sc-title', id: 'sc-title', text: c.agent.name }),
                h('p', { class: 'sc-subtitle' }, el.role, el.status),
            ),
            h('button', { type: 'button', class: 'sc-close', 'aria-label': copy('close'), onclick: closePanel }, icon('close')),
        );

        el.list = h('ol', { class: 'sc-list', 'aria-live': 'polite', 'aria-relevant': 'additions' });
        el.noticeText = h('p', { class: 'sc-notice-text' });
        el.noticeEmail = h('input', {
            class: 'sc-input',
            type: 'email',
            inputmode: 'email',
            autocomplete: 'email',
            'aria-label': copy('email_label'),
            placeholder: copy('email_placeholder') || null,
        });
        el.noticeSave = h('button', { type: 'submit', class: 'sc-button', text: copy('email_save') });
        el.noticeError = h('p', { class: 'sc-field-error', hidden: true });
        el.noticeForm = h(
            'form',
            {
                class: 'sc-inline-email',
                novalidate: true,
                onsubmit: (event) => {
                    event.preventDefault();
                    saveEmail();
                },
            },
            h('div', { class: 'sc-inline-row' }, el.noticeEmail, el.noticeSave),
            el.noticeError,
        );
        el.notice = h('div', { class: 'sc-notice', role: 'status', hidden: true }, el.noticeText, el.noticeForm);
        el.noticeEmail.value = session.get('email') || '';
        el.noticeEmail.addEventListener('input', () => {
            if (el.noticeEmail.value) session.set('email', el.noticeEmail.value);
            else session.del('email');
        });

        el.quick = h(
            'div',
            { class: 'sc-quick', role: 'group', 'aria-label': copy('quick_replies_label') || null, hidden: true },
            c.quickReplies.map((reply) => h('button', { type: 'button', class: 'sc-chip', 'data-reply': reply, text: reply, onclick: () => send(reply) })),
        );
        el.scroller = h('div', { class: 'sc-body' }, el.list, el.quick, el.notice);

        el.alertText = h('p', { class: 'sc-alert-text' });
        el.alertFallback = h('a', { class: 'sc-alert-mail' });
        el.alert = h(
            'div',
            { class: 'sc-alert', role: 'alert', hidden: true },
            h('span', { class: 'sc-alert-icon' }, icon('alert')),
            h(
                'div',
                { class: 'sc-alert-main' },
                el.alertText,
                el.alertFallback,
                h('button', { type: 'submit', class: 'sc-chip sc-chip--small', text: copy('retry') }),
            ),
        );

        el.input = h('textarea', {
            class: 'sc-textarea',
            rows: '1',
            maxlength: String(c.maxLength),
            placeholder: copy('placeholder') || null,
            'aria-label': copy('placeholder'),
            enterkeyhint: 'send',
        });
        el.send = h('button', { type: 'submit', class: 'sc-send', 'aria-label': copy('send') }, icon('send'));
        el.honeypot = h('input', { class: 'sc-hp', type: 'text', name: 'website', tabindex: '-1', autocomplete: 'off', 'aria-hidden': 'true' });

        const privacy = copy('privacy_note') || (c.privacyUrl && copy('privacy_link'));
        el.form = h(
            'form',
            {
                class: 'sc-composer',
                novalidate: true,
                onsubmit: (event) => {
                    event.preventDefault();
                    if (el.input.value.trim()) send(el.input.value, true);
                    else el.input.focus();
                },
            },
            el.alert,
            h('div', { class: 'sc-row' }, el.input, el.send),
            el.honeypot,
            privacy
                ? h(
                      'p',
                      { class: 'sc-privacy' },
                      copy('privacy_note'),
                      c.privacyUrl && copy('privacy_link')
                          ? [' ', h('a', { href: c.privacyUrl, target: '_blank', rel: 'noopener', text: copy('privacy_link') })]
                          : null,
                  )
                : null,
        );

        el.panel = h(
            'section',
            { class: 'sc-panel', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'sc-title', tabindex: '-1', hidden: true },
            head,
            el.scroller,
            el.form,
        );

        el.bubbleLabel = h('span', { class: 'sc-bubble-label', text: copy('bubble_label') });
        el.bubble = h(
            'button',
            { type: 'button', class: 'sc-bubble', 'aria-haspopup': 'dialog', 'aria-expanded': 'false', onclick: toggle },
            face(true),
            el.bubbleLabel,
            h('span', { class: 'sc-bubble-x' }, icon('close')),
        );

        el.wrap = h('div', { class: 'sc' + (still ? ' sc--still' : ''), hidden: true }, el.probe, el.scrim, el.teaser, el.teaserLive, el.panel, el.bubble);
        el.dots = Array.from(el.wrap.querySelectorAll('[data-dot]'));
        el.badge = el.wrap.querySelector('.sc-badge');

        el.input.addEventListener('input', () => {
            if (el.input.value) session.set('draft', el.input.value);
            else session.del('draft');
            autosize();
        });
        el.input.addEventListener('keydown', (event) => {
            const coarse = window.matchMedia('(pointer: coarse)').matches; // on touch, Enter is a newline
            if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && !coarse) {
                event.preventDefault();
                el.form.requestSubmit();
            }
        });
        shadow.addEventListener('keydown', trapFocus);
        shadow.addEventListener('focusin', () => {
            S.focusInside = true;
        });
        shadow.addEventListener('focusout', (event) => {
            S.focusInside = event.relatedTarget !== null && shadow.contains(event.relatedTarget);
        });

        shadow.replaceChildren(el.wrap);
        S.el = el;
        S.nodes.clear();
        el.input.value = session.get('draft') || '';

        const reveal = () => {
            el.wrap.hidden = false;
            render();
            place();
            trackViewport();
            autosize();
            scrollToEnd();
            if (S.open && S.focusInside) focusPanel();
            window.setTimeout(() => el.wrap.classList.remove('sc--still'), 400);
        };

        if (S.sheets) {
            shadow.adoptedStyleSheets = S.sheets;
            reveal();
        } else if (c.stylesheet) {
            // The stylesheets must live inside the shadow root: the widget's own first, then
            // the host's, so host rules win at equal specificity. After the first load they
            // are turned into constructable sheets so re-mounts render without a flash.
            const links = [c.stylesheet, ...c.stylesheets].map((href) => h('link', { rel: 'stylesheet', href }));
            const loads = links.map(
                (link) =>
                    new Promise((resolve) => {
                        link.addEventListener('load', () => resolve(true), { once: true });
                        link.addEventListener('error', () => resolve(false), { once: true });
                    }),
            );
            shadow.prepend(...links);
            Promise.all(loads).then((loaded) => {
                // A host stylesheet that fails is skipped; without its own the widget stays hidden.
                if (!loaded[0]) return;
                try {
                    S.sheets = links
                        .filter((link, index) => loaded[index])
                        .map((link) => {
                            const sheet = new CSSStyleSheet();
                            sheet.replaceSync(Array.from(link.sheet.cssRules, (rule) => rule.cssText).join('\n'));
                            return sheet;
                        });
                } catch {
                    /* cross-origin stylesheet: re-mounts load the links again */
                }
                reveal();
            });
        }
        // Without a stylesheet the widget stays hidden rather than render unstyled.
    }

    function render() {
        const el = S.el;
        if (!el || !S.cfg) return;
        const c = S.cfg;
        const availability = ['online', 'reachable', 'away'].includes(S.availability) ? S.availability : null;
        const statusText = availability ? copy(availability) : '';

        // Follow new content only when the visitor was already reading the end.
        const nearBottom = el.scroller.scrollHeight - el.scroller.scrollTop - el.scroller.clientHeight < 80;
        el.wrap.classList.toggle('sc--open', S.open);
        el.panel.hidden = !S.open;
        el.scrim.hidden = !S.open;

        // Bubble: indicator, unread badge, accessible name.
        for (const dot of el.dots) {
            dot.hidden = !availability;
            dot.className = 'sc-dot' + (availability ? ' sc-dot--' + availability : '');
        }
        const showBadge = S.unread > 0 && !S.open;
        el.badge.hidden = !showBadge;
        el.badge.textContent = S.unread > 9 ? '9+' : String(S.unread);
        el.bubble.setAttribute('aria-expanded', String(S.open));
        el.bubble.setAttribute(
            'aria-label',
            S.open ? copy('close') : [copy('bubble_label'), statusText, showBadge ? copy('unread', { count: S.unread }) : ''].filter(Boolean).join(', '),
        );

        // Header status.
        el.status.textContent = statusText;
        el.status.hidden = !statusText;
        el.role.hidden = !c.agent.role;
        el.status.classList.toggle('sc-status--sep', !!(statusText && c.agent.role));

        renderMessages();
        renderNotice();

        // Quick replies start a conversation; once there is one, the visitor just types.
        el.quick.hidden = el.quick.children.length === 0 || S.sending || S.messages.length > 0 || hasConversation();
        el.send.disabled = S.sending;

        el.alert.hidden = !S.error;
        if (S.error) {
            el.alertText.textContent = S.error.message;
            el.alertFallback.hidden = !S.error.fallback;
            el.alertFallback.textContent = S.error.fallback;
            if (S.error.fallback) el.alertFallback.setAttribute('href', 'mailto:' + S.error.fallback);
        }

        // Teaser.
        const teaser = S.teaser && !S.open ? S.teaser : null;
        el.teaser.hidden = !teaser;
        if (teaser && el.teaserText.textContent !== teaser.message) {
            el.teaserText.textContent = teaser.message;
            el.teaserLive.textContent = teaser.message;
        }
        if (!teaser) el.teaserLive.textContent = '';
        if (nearBottom) scrollToEnd();
    }

    function renderMessages() {
        const el = S.el;
        const greeting = S.greeting || copy('greeting');
        const items = [];
        if (greeting) items.push({ id: 'greeting:' + greeting, author: 'staff', body: greeting, created_at: null });
        items.push(...S.messages);
        if (S.pending) items.push(S.pending);
        if (S.conversation && S.conversation.status === 'closed' && copy('closed_notice')) {
            items.push({ id: 'closed:' + S.conversation.id, author: 'system', body: copy('closed_notice'), created_at: null });
        }

        const keys = new Set();
        let previous = null;
        items.forEach((message, index) => {
            const key = String(message.id);
            keys.add(key);
            let node = S.nodes.get(key);
            if (!node) {
                node = messageNode(message);
                S.nodes.set(key, node);
            }
            const next = items[index + 1];
            node.classList.toggle('sc-msg--end', !next || next.author !== message.author || text(next.author_name) !== text(message.author_name));
            node.classList.toggle('sc-msg--pending', message.pending === true);
            updateMeta(node, message);
            const expected = previous ? previous.nextSibling : el.list.firstChild;
            if (expected !== node) el.list.insertBefore(node, expected);
            previous = node;
        });
        for (const [key, node] of S.nodes) {
            if (!keys.has(key)) {
                node.remove();
                S.nodes.delete(key);
            }
        }
    }

    function messageNode(message) {
        const author = ['visitor', 'staff', 'system'].includes(message.author) ? message.author : 'system';
        const body = h('div', { class: 'sc-msg-body' });
        appendLinkified(body, message.body);
        // A staff reply shows the person who wrote it (name and picture) when known.
        const person = author === 'staff' && (text(message.author_name) || text(message.author_avatar))
            ? { name: text(message.author_name) || S.cfg.agent.name, avatar: text(message.author_avatar) }
            : null;
        const who = author === 'visitor' ? copy('you') : author === 'staff' ? (person ? person.name : S.cfg.agent.name) : '';
        const node = h(
            'li',
            { class: 'sc-msg sc-msg--' + author },
            author === 'staff' ? h('span', { class: 'sc-msg-avatar' }, face(false, person)) : null,
            h(
                'div',
                { class: 'sc-msg-main' },
                who ? h('span', { class: 'sc-sr', text: who + ': ' }) : null,
                body,
                h('span', { class: 'sc-time', 'aria-hidden': person ? 'true' : null }),
                h('span', { class: 'sc-sr sc-mailed-sr' }),
            ),
        );
        node.scPerson = person;
        updateMeta(node, message);
        return node;
    }

    // The line under a message: who and when, plus "also emailed" once a reply went out by
    // mail. Kept up to date because a reply can be mailed after it was first shown.
    function updateMeta(node, message) {
        const time = message.created_at ? formatTime(message.created_at) : '';
        const mailed = text(message.mailed_at) ? copy('mailed') : '';
        const person = node.scPerson;
        const meta = [person && time ? person.name : '', time, mailed].filter(Boolean).join(' · ');
        const timeEl = node.querySelector('.sc-time');
        const mailedEl = node.querySelector('.sc-mailed-sr');
        if (timeEl && timeEl.textContent !== meta) timeEl.textContent = meta;
        // The visible line is hidden from screen readers when it repeats the name; say the mail part anyway.
        const spoken = person && mailed ? ' (' + mailed + ')' : '';
        if (mailedEl && mailedEl.textContent !== spoken) mailedEl.textContent = spoken;
    }

    // One card at the end of the message list carries every email prompt, so there is only
    // ever one email field: the optional offer after the first visitor message, the
    // reply-time notice (with the field while no email is known), and the saved line.
    function renderNotice() {
        const el = S.el;
        if (!el) return;
        const c = S.conversation;
        const active = c !== null && c.status !== 'closed';
        const anonymous = !S.cfg.identified && !S.emailKnown;
        const overdue = active && replyOverdue();
        const asked = active && S.messages.some((message) => message.author === 'visitor');
        const ask = anonymous && asked;
        const wasHidden = el.notice.hidden;

        let message = '';
        if (active && emailSavedShown()) message = copy('email_saved') || (overdue ? copy('reply_time_notice') : '');
        else if (overdue) message = anonymous ? copy('reply_time_notice_no_email') : copy('reply_time_notice');
        else if (ask) message = copy('email_hint');

        el.notice.hidden = !message;
        el.notice.classList.toggle('sc-notice--quiet', !ask && !overdue);
        if (el.noticeText.textContent !== message) el.noticeText.textContent = message;
        el.noticeForm.hidden = !ask || !message;
        el.noticeError.hidden = !S.emailError;
        el.noticeError.textContent = S.emailError;
        if (wasHidden && !el.notice.hidden) scrollToEnd();
    }

    /* ------------------------------------------------------------------ mounting */

    function detach() {
        clearTimeout(S.pollTimer);
        S.pollTimer = 0;
        S.el = null;
        S.root = null;
        S.nodes.clear();
        S.bottomPx = '';
    }

    function stripOpenParam() {
        try {
            const url = new URL(window.location.href);
            if (!url.searchParams.has('support-chat')) return;
            url.searchParams.delete('support-chat');
            window.history.replaceState(window.history.state, '', url.toString());
        } catch {
            /* ignore */
        }
    }

    // Visitor and page state, from the inline bootstrap or from a boot answer.
    function applyVisitor(firstMount) {
        S.availability = S.cfg.availability;
        if (firstMount) S.unread = S.cfg.unread;
        if (S.cfg.open) {
            S.open = true;
            session.set('open', '1');
            stripOpenParam();
        }
        S.root.hidden = !S.cfg.visible;
        if (!S.cfg.visible) {
            S.teaser = null;
            if (S.open) {
                S.open = false;
                session.del('open');
            }
        }

        // Trigger clocks start when the visitor first reaches a matching page in this tab.
        activity.lastInput = Date.now();
        for (const trigger of S.cfg.proactive.triggers) {
            if (!session.get('p:first:' + trigger.key)) session.set('p:first:' + trigger.key, Date.now());
        }
        if (S.teaser && !S.cfg.proactive.triggers.some((trigger) => trigger.key === S.teaser.key)) S.teaser = null;
        // A teaser's greeting belongs to its page until a conversation starts from it.
        if (S.greeting && !S.cfg.hasConversation && !S.conversation && !S.cfg.proactive.triggers.some((trigger) => trigger.message === S.greeting)) {
            S.greeting = null;
            session.del('greeting');
        }
    }

    function afterVisitor() {
        if (S.cfg.hasConversation || S.conversation) refresh().then(() => schedulePoll(true));
        syncEcho();
    }

    // Deferred bootstrap: fetch what the markup leaves out, for the page the visitor is on.
    async function bootPage(firstMount) {
        const endpoint = S.cfg && S.cfg.endpoints.boot;
        if (!endpoint) return;
        const href = window.location.href;
        const seq = ++S.bootSeq;
        S.bootedUrl = href;

        const response = await request('GET', endpoint + (endpoint.includes('?') ? '&' : '?') + 'url=' + encodeURIComponent(href));
        if (seq !== S.bootSeq || !S.cfg || !S.root || !response.ok || !isObject(response.data)) return;

        const data = response.data;
        const proactive = { ...(isObject(S.raw.proactive) ? S.raw.proactive : {}), ...(isObject(data.proactive) ? data.proactive : {}) };
        S.cfg = normalize({ ...S.raw, ...data, proactive, deferred: true });
        applyVisitor(firstMount);
        render();
        place();
        afterVisitor();
    }

    function navigated() {
        if (!S.cfg || !S.cfg.deferred || !S.root) return;
        // Inertia fires navigate on the first page too; only a new URL needs a new boot.
        window.setTimeout(() => {
            if (S.cfg && S.cfg.deferred && window.location.href !== S.bootedUrl) bootPage(false);
        }, 0);
    }

    function mount() {
        const root = document.querySelector(ROOT_SELECTOR);
        if (root && root === S.root) return;
        if (!root) {
            if (S.root && !S.root.isConnected) detach();
            return;
        }

        const node = root.querySelector(CONFIG_SELECTOR) || document.querySelector(CONFIG_SELECTOR);
        let raw;
        try {
            raw = JSON.parse(node ? node.textContent : '');
        } catch {
            return;
        }

        const firstMount = S.cfg === null;
        detach();
        S.raw = isObject(raw) ? raw : {};
        S.cfg = normalize(raw);
        S.root = root;
        S.fetched = false;
        if (firstMount) S.open = session.get('open') === '1';

        if (S.cfg.deferred) {
            // Hidden until the boot answer says whether this page shows the bubble.
            root.hidden = true;
            build(!firstMount || S.open);
            bootPage(firstMount);
            return;
        }

        applyVisitor(firstMount);
        build(!firstMount || S.open);
        afterVisitor();
    }

    function tick() {
        if (!S.root || !S.root.isConnected) mount();
        if (!S.el || S.root.hidden) return;
        place();
        if (S.open && awaitingSince() !== null) renderNotice();
        proactiveTick();
    }

    function start() {
        const passive = { capture: true, passive: true };
        const isField = (target) => target instanceof Element && (target.matches('input, textarea, select') || target.isContentEditable);
        const touch = () => {
            activity.lastInput = Date.now();
        };

        document.addEventListener('pointerdown', () => {
            activity.pointerDown = true;
            touch();
        }, passive);
        document.addEventListener('pointerup', () => {
            activity.pointerDown = false;
        }, passive);
        document.addEventListener('pointercancel', () => {
            activity.pointerDown = false;
        }, passive);
        document.addEventListener('click', () => {
            activity.lastClick = Date.now();
        }, passive);
        document.addEventListener('submit', () => {
            activity.lastSubmit = Date.now();
        }, passive);
        document.addEventListener('input', (event) => {
            if (isField(event.target)) activity.lastTyping = Date.now();
        }, passive);
        document.addEventListener('keydown', (event) => {
            touch();
            if (isField(event.target)) activity.lastTyping = Date.now();
        }, passive);
        for (const type of ['pointermove', 'wheel', 'touchstart', 'scroll']) document.addEventListener(type, touch, passive);

        document.addEventListener('keydown', (event) => {
            if (event.key !== 'Escape' || event.defaultPrevented) return;
            if (S.open) {
                closePanel();
            } else if (S.teaser && S.focusInside) {
                dismissTeaser();
            }
        });

        document.addEventListener('click', (event) => {
            const trigger = event.target instanceof Element ? event.target.closest('[data-support-chat-open]') : null;
            if (!trigger) return;
            event.preventDefault();
            openPanel();
        });

        document.addEventListener('visibilitychange', () => {
            if (document.hidden) {
                clearTimeout(S.pollTimer);
                S.pollTimer = 0;
            } else if (hasConversation()) {
                refresh().then(() => schedulePoll(true));
            }
        });

        window.addEventListener('resize', () => {
            place();
            trackViewport();
        });
        if (window.visualViewport) {
            window.visualViewport.addEventListener('resize', trackViewport);
            window.visualViewport.addEventListener('scroll', trackViewport);
        }

        document.addEventListener('livewire:navigated', mount);
        document.addEventListener('inertia:navigate', navigated);
        document.addEventListener('support-chat:navigate', navigated);
        window.addEventListener('popstate', navigated);
        window.addEventListener('pageshow', (event) => {
            if (event.persisted && hasConversation()) refresh();
        });
        window.setInterval(tick, 1000);

        mount();
    }

    window.SupportChat = Object.freeze({
        open: openPanel,
        close: closePanel,
        toggle,
        send(value) {
            openPanel();
            return send(value);
        },
        __mount: mount,
    });

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, { once: true });
    else start();
})();
