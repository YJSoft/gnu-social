/**
 * Shows that there are new notes or notifications, without having to reload. The pages work the same without this
 *
 * What it gets is only that something changed. Then it gets the page itself again, as that's where it's known what belongs
 * in it, and shows how many are new. They aren't added until asked for, so that nothing moves while reading
 */
(() => {
    'use strict';
    const config = document.getElementById('streaming').dataset;
    const FEED = 'main section.feed';
    const path = location.pathname;
    const page = new URLSearchParams(location.search).get('page');
    const isFirst = page === null || page === '1';
    const isConversation = path.startsWith('/conversation/');
    const isNotifications = path === '/feed/notifications';

    const ids = root => [...root.querySelectorAll('article.note[id^="note-anchor-"]')].map(note => note.id);
    const currentFeed = () => document.querySelector(FEED);

    // New notes

    let ready = null; // The feed with the new ones
    let added = []; // What's new in it
    let dirty = false;
    let fetching = false;
    let timer = null;
    let last = 0;

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'new-notes button-primary';
    button.hidden = true;
    const status = document.createElement('div');
    status.className = 'new-notes-container';
    status.setAttribute('aria-live', 'polite');
    status.append(button);

    const show = () => {
        button.hidden = added.length === 0;
        button.textContent = added.length === 1 ? config.one : config.many.replace('{count}', added.length);
    };

    button.addEventListener('click', () => {
        const feed = currentFeed();
        if (!ready || !feed) {
            return;
        }
        feed.replaceWith(ready);
        const notes = added.map(id => document.getElementById(id)).filter(Boolean);
        notes.forEach(note => note.classList.add('note-new'));
        const first = isConversation ? notes[0] : ready;
        ready = null;
        added = [];
        show();
        if (isNotifications) {
            fetch(path); // So that they count as seen
        }
        const calm = matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (isConversation) {
            first?.scrollIntoView({block: 'center', behavior: calm ? 'auto' : 'smooth'});
        } else {
            scrollTo({top: 0, behavior: calm ? 'auto' : 'smooth'});
        }
        notes[0]?.focus({preventScroll: true});
    });

    const refresh = async () => {
        timer = null;
        if (!dirty || fetching || document.hidden || !currentFeed()) {
            return;
        }
        dirty = false;
        fetching = true;
        last = Date.now();
        try {
            const response = await fetch(location.href.split('#')[0], {headers: {'X-Requested-With': 'XMLHttpRequest'}});
            if (response.ok && !response.redirected) {
                const loaded = new DOMParser().parseFromString(await response.text(), 'text/html');
                config.ticket = loaded.getElementById('streaming')?.dataset.ticket ?? config.ticket;
                const feed = loaded.querySelector(FEED);
                if (feed) {
                    const known = new Set(ids(currentFeed()));
                    added = ids(feed).filter(id => !known.has(id));
                    ready = added.length > 0 ? document.importNode(feed, true) : null;
                    show();
                }
            }
        } catch {
            // It will be tried again with the next one
        }
        fetching = false;
        if (dirty) {
            schedule();
        }
    };

    // There can be many at once, such as with relays, so wait for a bit to get them together
    const schedule = () => {
        dirty = true;
        if (timer === null && !document.hidden && isFirst) {
            timer = setTimeout(refresh, Math.max(800, last + 10000 - Date.now()));
        }
    };

    const isRelevant = note => {
        if (document.getElementById(`note-anchor-${note.id}`)) {
            return false;
        } else if (isConversation) {
            return note.conversation === path;
        } else if (path === '/feed/home') {
            return note.home;
        } else if (path === '/feed/public') {
            return note.local;
        }
        return !isNotifications;
    };

    const remove = id => {
        const anchor = `note-anchor-${id}`;
        document.getElementById(anchor)?.remove();
        ready?.querySelector(`#${CSS.escape(anchor)}`)?.remove();
        added = added.filter(other => other !== anchor);
        show();
    };

    // Notifications

    const title = document.title;
    const setUnseen = count => {
        document.querySelectorAll('[data-badge="feed_notifications"]').forEach(badge => {
            badge.textContent = count > 99 ? '99+' : count;
            badge.hidden = count === 0;
        });
        document.title = count > 0 ? `(${count > 99 ? '99+' : count}) ${title}` : title;
    };

    // Connection

    let socket = null;
    let failures = 0;
    let missed = false;

    const on = {
        note: note => isRelevant(note) && schedule(),
        edit: () => {},
        delete: note => remove(note.id),
        notification: ({unseen}) => {
            setUnseen(unseen);
            if (isNotifications) {
                schedule();
            }
        },
        seen: () => setUnseen(0),
    };

    const connect = () => {
        if (socket !== null || document.hidden) {
            return;
        }
        const url = new URL('/api/v1/streaming/page', location.href);
        url.protocol = url.protocol.replace('http', 'ws');
        url.searchParams.set('ticket', config.ticket);
        socket = new WebSocket(url);
        socket.addEventListener('open', () => {
            failures = 0;
            if (missed) {
                missed = false;
                schedule();
            }
        });
        socket.addEventListener('message', ({data}) => {
            const {event, payload} = JSON.parse(data);
            on[event]?.(payload);
        });
        socket.addEventListener('close', () => {
            socket = null;
            missed = true;
            if (document.hidden) {
                return;
            }
            ++failures;
            if (failures === 3) {
                schedule(); // It also gets another ticket, if that's what's wrong
            }
            setTimeout(connect, Math.min(60000, 1000 * 2 ** failures) * (0.5 + Math.random()));
        });
    };

    // There's no need for it while no one is looking, but leave some time as they may be back soon
    let hiding = null;
    document.addEventListener('visibilitychange', () => {
        clearTimeout(hiding);
        if (document.hidden) {
            hiding = setTimeout(() => socket?.close(), 60000);
            return;
        }
        connect();
        if (dirty) {
            schedule();
        }
    });

    if (isFirst && currentFeed()) {
        currentFeed().before(status);
    }
    const badge = document.querySelector('[data-badge="feed_notifications"]:not([hidden])');
    if (badge && !isNotifications) {
        document.title = `(${badge.textContent.trim()}) ${title}`;
    }
    connect();
})();
