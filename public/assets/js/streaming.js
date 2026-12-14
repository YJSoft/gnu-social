/**
 * Shows that there are new notes or notifications, without having to reload. The pages work the same without this
 *
 * What it gets is only that something changed. Then it gets the page itself again, as that's where it's known what belongs
 * in it. Depending on the settings of each one, what's new is added right away, without moving what's being read, or a
 * button shows how many there are
 */
(() => {
    'use strict';
    const config = document.getElementById('streaming').dataset;
    const FEED = 'main section.feed';
    const path = location.pathname;
    const page = new URLSearchParams(location.search).get('page');
    const isLive = 'live' in config;
    const isFirst = page === null || page === '1';
    const isConversation = path.startsWith('/conversation/');
    const isNotifications = path === '/feed/notifications';

    // A reply can be there both on its own and below what it replies to. Notifications are each about a note, which can
    // be in more than one of them, so they're what is counted there
    const UNIT = isNotifications ? 'article.notification[id^="notification-"]' : 'article.note[id^="note-anchor-"]';
    const ids = root => [...new Set([...root.querySelectorAll(UNIT)].map(note => note.id))];
    const withId = (root, id) => [...root.querySelectorAll(`[id="${CSS.escape(id)}"]`)];
    const currentFeed = () => document.querySelector(FEED);

    // New notes

    let ready = null; // The feed with the new ones
    let added = []; // What's new in it
    let dirty = false;
    let fetching = false;
    let timer = null;
    let next = 0; // When it can be loaded again
    let resumed = false; // Something may have been missed, including what was deleted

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

    // Adding them right away

    const MAX_CONVERSATIONS = 100;

    /**
     * A feed has conversations, each one ending with a line. Its replies have a mark before each one, and they can have
     * replies too
     */
    const split = (container, isReplies) => {
        const units = [];
        let nodes = [];
        const end = () => {
            if (nodes.length > 0) {
                const note = nodes.find(node => node.matches('article.note'));
                units.push({id: note?.id ?? 'other', note, replies: nodes.find(node => node.matches('.note-replies')), nodes});
            }
            nodes = [];
        };
        for (const node of container.children) {
            if (isReplies && node.matches('.note-replies-indicator, a')) {
                end();
            }
            nodes.push(node);
            if (!isReplies && node.matches('hr')) {
                end();
            }
        }
        end();
        return units;
    };

    // Don't take away what's being used
    const isBusy = node => node.contains(document.activeElement)
        || node.querySelector('details[open]') !== null
        || [...node.querySelectorAll('video, audio')].some(media => !media.paused);

    const textOf = note => {
        const copy = note.cloneNode(true);
        copy.querySelectorAll('time').forEach(time => time.remove());
        return copy.textContent.replace(/\s+/g, ' ');
    };

    const updateNote = (old, fresh) => {
        if (textOf(old) !== textOf(fresh) && !isBusy(old)) {
            old.replaceWith(fresh);
            return fresh;
        }
        const times = fresh.querySelectorAll('time');
        old.querySelectorAll('time').forEach((time, i) => {
            if (times[i]) {
                time.textContent = times[i].textContent;
            }
        });
        return old;
    };

    const updateUnit = (old, fresh) => {
        if (old.note && fresh.note) {
            old.nodes[old.nodes.indexOf(old.note)] = updateNote(old.note, fresh.note);
        } else if (old.nodes[0].textContent !== fresh.nodes[0].textContent) {
            old.nodes[0].replaceWith(fresh.nodes[0]);
            old.nodes[0] = fresh.nodes[0];
        }
        if (old.replies && fresh.replies) {
            merge(old.replies.querySelector('.replies'), fresh.replies.querySelector('.replies'), true);
        } else if (fresh.replies) {
            const i = old.nodes.findIndex(node => node.matches('article.note'));
            old.nodes[i].after(fresh.replies);
            old.nodes.splice(i + 1, 0, fresh.replies);
        } else if (old.replies && !isBusy(old.replies)) {
            old.replies.remove();
            old.nodes = old.nodes.filter(node => node !== old.replies);
        }
    };

    const merge = (container, loaded, isReplies) => {
        const current = split(container, isReplies);
        const fresh = split(loaded, isReplies);
        const wanted = new Set(fresh.map(unit => unit.id));
        const everywhere = new Set(ids(loaded));
        const lastKnown = current.findLastIndex(unit => wanted.has(unit.id));

        // What's no longer in the first page is still being looked at, unless it was deleted or is now somewhere else
        current.forEach((unit, i) => {
            if (wanted.has(unit.id)) {
                return;
            }
            if (isReplies || (resumed && i < lastKnown) || everywhere.has(unit.id)) {
                unit.nodes.forEach(node => node.remove());
            } else if (i < lastKnown) {
                container.append(...unit.nodes);
            }
        });

        const known = new Map(current.map(unit => [unit.id, unit]));
        let cursor = container.firstElementChild;
        for (const unit of fresh) {
            const old = known.get(unit.id);
            if (old) {
                const isInPlace = old.nodes[0] === cursor;
                updateUnit(old, unit);
                if (!isInPlace) {
                    old.nodes.forEach(node => container.insertBefore(node, cursor));
                }
                cursor = isInPlace ? old.nodes.at(-1).nextElementSibling : cursor;
            } else {
                unit.nodes.forEach(node => container.insertBefore(node, cursor));
            }
        }
        if (!isReplies) {
            split(container, false).slice(MAX_CONVERSATIONS).forEach(unit => unit.nodes.forEach(node => node.remove()));
        }
    };

    const isAtTop = () => scrollY < 80;

    /**
     * Make changes without moving what's being read. Some browsers do it themselves, but not all of them
     */
    const keepingPosition = change => {
        const top = document.querySelector('.feed-header')?.getBoundingClientRect().bottom ?? 0;
        const places = isAtTop() && !isConversation ? [] : [...document.querySelectorAll(`${FEED} article.note`)]
            .map(note => [note, note.getBoundingClientRect()])
            .filter(([, place]) => place.bottom > top && place.top < innerHeight)
            .map(([note, place]) => [note, place.top]);
        const root = document.documentElement;
        root.style.overflowAnchor = 'none';
        change();
        // Or its newer version, if it was replaced
        const same = places.map(([note, place]) => [note.isConnected ? note : note.id && document.getElementById(note.id), place]).find(([note]) => note);
        if (same) {
            scrollBy({top: same[0].getBoundingClientRect().top - same[1], behavior: 'instant'});
        }
        requestAnimationFrame(() => requestAnimationFrame(() => {
            root.style.overflowAnchor = '';
        }));
    };

    const addNow = (feed, known) => keepingPosition(() => {
        const old = currentFeed();
        const isFollowed = ids(feed).some(id => known.has(id));
        // When someone else does the same, a notification takes in the one before and moves up, so they're all redone
        if (isNotifications || old.matches('.feed-empty') || feed.matches('.feed-empty') || !isFollowed) {
            old.replaceWith(feed);
        } else {
            merge(old, feed, false);
        }
        ids(currentFeed()).filter(id => !known.has(id)).forEach(id => withId(document, id).forEach(note => note.classList.add('note-new')));
    });

    // Both

    const refresh = async () => {
        timer = null;
        if (!dirty || fetching || document.hidden || !currentFeed()) {
            return;
        }
        dirty = false;
        fetching = true;
        const started = Date.now();
        try {
            const response = await fetch(location.href.split('#')[0], {
                // Unless it says so, these count as seen
                headers: isLive && isNotifications ? {} : {'X-Requested-With': 'XMLHttpRequest'},
            });
            if (response.ok && !response.redirected) {
                const loaded = new DOMParser().parseFromString(await response.text(), 'text/html');
                config.ticket = loaded.getElementById('streaming')?.dataset.ticket ?? config.ticket;
                const feed = loaded.querySelector(FEED);
                if (feed) {
                    const known = new Set(ids(currentFeed()));
                    const imported = document.importNode(feed, true);
                    added = ids(feed).filter(id => !known.has(id));
                    // If there's so much that there's something missing in between, it can't just be added
                    if (isLive && (isAtTop() || known.size === 0 || added.length < ids(feed).length)) {
                        addNow(imported, known);
                        added = [];
                    }
                    ready = added.length > 0 ? imported : null;
                    show();
                    resumed = false;
                }
                const subscribers = loaded.querySelector('main .new-subscriptions');
                if (isLive && subscribers) {
                    document.querySelector('main .new-subscriptions')?.remove();
                    currentFeed().before(document.importNode(subscribers, true));
                }
            }
        } catch {
            // It will be tried again with the next one
        }
        // It's the same as opening the page, so don't ask for more than what the server can give
        const now = Date.now();
        next = now + Math.max(isLive ? 1500 : 5000, 4 * (now - started));
        fetching = false;
        if (dirty) {
            schedule();
        }
    };

    // There can be many at once, such as with relays, so wait for a bit to get them together
    const schedule = () => {
        dirty = true;
        if (timer === null && !document.hidden && isFirst) {
            timer = setTimeout(refresh, Math.max(isLive ? 150 : 800, next - Date.now()));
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
        const drop = note => {
            const [before, replies] = [note.previousElementSibling, note.nextElementSibling];
            if (replies?.matches('.note-replies') && !replies.querySelector('article.note')) {
                const line = replies.nextElementSibling;
                replies.remove();
                line?.matches('hr') && line.remove();
            } else if (replies?.matches('hr')) {
                replies.remove();
            }
            before?.matches('.note-replies-indicator') && before.remove();
            note.remove();
        };
        keepingPosition(() => withId(document, anchor).forEach(drop));
        if (ready) {
            withId(ready, anchor).forEach(drop);
        }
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
        edit: note => isLive && document.getElementById(`note-anchor-${note.id}`) && schedule(),
        delete: note => isNotifications ? document.getElementById(`note-anchor-${note.id}`) && schedule() : remove(note.id),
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
                resumed = true;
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
