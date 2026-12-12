/**
 * Choose an emoji when writing a note, be it a standard one or one of this server
 */
(() => {
    'use strict';

    const TONE = 'emoji-tone';
    const FREQUENT = 'emoji-frequent';
    const MAX_FREQUENT = 16;

    // It may not be available, such as in some private windows
    const load = (key, otherwise) => {
        try {
            return JSON.parse(localStorage.getItem(key)) ?? otherwise;
        } catch {
            return otherwise;
        }
    };
    const save = (key, value) => {
        try {
            localStorage.setItem(key, JSON.stringify(value));
        } catch {
            // It only isn't remembered
        }
    };

    const lists = new Map();
    const getList = url => {
        if (!lists.has(url)) {
            const list = fetch(url).then(response => response.ok ? response.json() : Promise.reject(new Error(response.status)));
            list.catch(() => lists.delete(url)); // Try again the next time
            lists.set(url, list);
        }
        return lists.get(url);
    };

    /**
     * Whether the fonts here have the ones of a version, from one of them. Otherwise they're seen as a box, or as several
     */
    const isSupported = (() => {
        const known = new Map([[0, true]]);
        let context;
        return (version, emoji) => {
            if (!known.has(version)) {
                context ??= Object.assign(document.createElement('canvas'), { width: 32, height: 32 }).getContext('2d', { willReadFrequently: true });
                context.font = '20px "Apple Color Emoji", "Segoe UI Emoji", "Noto Color Emoji", sans-serif';
                context.textBaseline = 'top';
                const draw = color => {
                    context.clearRect(0, 0, 32, 32);
                    context.fillStyle = color;
                    context.fillText(emoji, 0, 4);
                    return context.getImageData(0, 0, 32, 32).data.join();
                };
                // Those with colours are the same with any of them
                known.set(version, context.measureText(emoji).width < context.measureText('😀').width * 1.5 && draw('#f00') === draw('#00f'));
            }
            return known.get(version);
        };
    })();

    const make = (tag, properties = {}, ...children) => {
        const element = Object.assign(document.createElement(tag), properties);
        element.append(...children);
        return element;
    };

    const makeSection = (name, buttons) => {
        const section = make('section', {}, make('h3', { textContent: name }), make('div', { className: 'emoji-picker-emojis' }, ...buttons));
        section.setAttribute('aria-label', name);
        return section;
    };

    const insert = (field, emoji) => {
        // Others may only recognise the ones with a name when they're apart from the rest
        const isCustom = emoji.startsWith(':');
        const before = field.value.slice(0, field.selectionStart);
        const space = !isCustom || before === '' || /\s$/.test(before) ? '' : ' ';
        field.setRangeText(`${space}${emoji}${isCustom ? ' ' : ''}`, field.selectionStart, field.selectionEnd, 'end');
        field.dispatchEvent(new Event('input', { bubbles: true }));
    };

    const start = picker => {
        const search = picker.querySelector('input');
        const tones = picker.querySelector('select');
        const list = picker.querySelector('.emoji-picker-list');
        const tabs = picker.querySelector('.emoji-picker-tabs');
        const empty = picker.querySelector('.emoji-picker-empty');
        const field = picker.closest('form').querySelector('textarea');
        let frequent = null;
        let loaded = false;

        const setTone = button => {
            if (button.tones) {
                button.textContent = tones.value === '0' ? button.dataset.emoji : button.tones[tones.value - 1];
            }
        };

        const addTab = (section, before = null) => {
            const first = section.querySelector('button');
            const name = section.getAttribute('aria-label');
            const tab = make('button', { type: 'button', title: name }, section === frequent ? '🕘' : first.firstChild.cloneNode(true));
            tab.setAttribute('aria-label', name);
            tab.addEventListener('click', () => {
                search.value = '';
                filter();
                list.scrollTop = section.offsetTop - list.offsetTop;
            });
            tab.section = section;
            tabs.insertBefore(tab, before);
        };

        // The group that's being seen
        const markTab = () => {
            const top = list.scrollTop + list.offsetTop + 1;
            const current = [...tabs.children].filter(tab => !tab.section.hidden && tab.section.offsetTop <= top).at(-1);
            for (const tab of tabs.children) {
                if (tab === current && !tab.hasAttribute('aria-current')) {
                    tab.setAttribute('aria-current', 'true');
                    tabs.scrollLeft = tab.offsetLeft - tabs.offsetLeft - tabs.clientWidth / 2;
                } else if (tab !== current) {
                    tab.removeAttribute('aria-current');
                }
            }
        };

        const getVisible = () => [...list.querySelectorAll('section:not([hidden]) button:not([hidden])')];

        const filter = () => {
            const words = search.value.toLowerCase().replaceAll(':', ' ').split(/\s+/).filter(Boolean);
            for (const section of list.querySelectorAll('section')) {
                let any = false;
                for (const button of section.querySelectorAll('button')) {
                    button.words ??= `${button.getAttribute('aria-label')} ${button.other ?? ''}`.toLowerCase();
                    button.hidden = !words.every(word => button.words.includes(word));
                    any ||= !button.hidden;
                }
                // They're also in the section where they belong
                section.hidden = !any || (words.length > 0 && section === frequent);
            }
            empty.hidden = getVisible().length > 0;
            setFocusable(getVisible()[0]);
        };

        // Only one can be reached with the tab key, and the rest from it with the arrows
        const setFocusable = button => {
            list.querySelector('button[tabindex="0"]')?.setAttribute('tabindex', '-1');
            button?.setAttribute('tabindex', '0');
        };

        const showFrequent = () => {
            if (frequent) {
                frequent.remove();
                tabs.firstChild.remove();
                frequent = null;
            }
            const all = new Map([...list.querySelectorAll('button')].map(button => [button.dataset.emoji, button]));
            const buttons = Object.entries(load(FREQUENT, {})).sort((a, b) => b[1] - a[1]).map(([emoji]) => all.get(emoji)).filter(Boolean).slice(0, MAX_FREQUENT);
            if (buttons.length > 0) {
                frequent = makeSection(picker.dataset.frequent, buttons.map(button => Object.assign(button.cloneNode(true), { tones: button.tones, hidden: false })));
                list.prepend(frequent);
                addTab(frequent, tabs.firstChild);
            }
        };

        const open = async () => {
            if (!loaded) {
                loaded = true;
                tones.value = String(load(TONE, 0));
                list.querySelectorAll('section').forEach(section => addTab(section));
                try {
                    for (const { name, emojis } of await getList(picker.dataset.emojis)) {
                        const buttons = emojis.filter(([emoji, , , version]) => isSupported(version, emoji)).map(([emoji, label, other, , variants]) => {
                            const button = make('button', { type: 'button', tabIndex: -1, title: label, textContent: emoji, other, tones: variants });
                            button.dataset.emoji = emoji;
                            button.setAttribute('aria-label', label);
                            setTone(button);
                            return button;
                        });
                        const section = makeSection(name, buttons);
                        list.insertBefore(section, empty);
                        addTab(section);
                    }
                } catch {
                    loaded = false;
                    tabs.replaceChildren(); // The ones of this server can still be used
                }
            }
            search.value = '';
            showFrequent();
            filter();
            list.scrollTop = 0;
            markTab();
        };

        picker.addEventListener('toggle', () => {
            if (picker.open) {
                open();
                // On a phone, the keyboard would hide them
                if (matchMedia('(hover: hover)').matches) {
                    search.focus();
                }
            }
        });
        list.addEventListener('scroll', markTab, { passive: true });
        search.addEventListener('input', () => {
            filter();
            list.scrollTop = 0;
        });
        tones.addEventListener('change', () => {
            save(TONE, Number(tones.value));
            list.querySelectorAll('button').forEach(setTone);
        });
        list.addEventListener('click', event => {
            const button = event.target.closest('button');
            if (button) {
                insert(field, button.tones ? button.textContent : button.dataset.emoji);
                const counts = load(FREQUENT, {});
                counts[button.dataset.emoji] = (counts[button.dataset.emoji] ?? 0) + 1;
                save(FREQUENT, counts);
            }
        });
        list.addEventListener('focusin', event => event.target.matches('button') && setFocusable(event.target));
        list.addEventListener('keydown', event => {
            const buttons = getVisible();
            const current = document.activeElement;
            const index = buttons.indexOf(current);
            const { left, top } = current.getBoundingClientRect();
            const isSameColumn = button => Math.abs(button.getBoundingClientRect().left - left) < 2;
            const next = {
                ArrowRight: () => buttons[index + 1],
                ArrowLeft: () => buttons[index - 1],
                ArrowDown: () => buttons.slice(index + 1).find(button => isSameColumn(button) && button.getBoundingClientRect().top > top),
                ArrowUp: () => buttons.slice(0, Math.max(index, 0)).findLast(button => isSameColumn(button) && button.getBoundingClientRect().top < top) ?? search,
            }[event.key]?.();
            if (next) {
                event.preventDefault();
                next.focus();
            }
        });
        // None of this is part of the note
        search.addEventListener('keydown', event => {
            if (event.key === 'Enter') {
                event.preventDefault();
                if (search.value.trim() !== '') {
                    getVisible()[0]?.click();
                }
            } else if (event.key === 'ArrowDown') {
                event.preventDefault();
                getVisible()[0]?.focus();
            }
        });
        picker.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                picker.open = false;
                field.focus();
            }
        });
        document.addEventListener('click', event => {
            if (picker.open && !event.composedPath().includes(picker)) {
                picker.open = false;
            }
        });
        picker.hidden = false;
    };

    document.querySelectorAll('.emoji-picker').forEach(start);
})();
