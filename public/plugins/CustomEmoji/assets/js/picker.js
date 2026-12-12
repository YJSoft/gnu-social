/**
 * Choose one of the custom emojis when writing a note, rather than having to know their names
 */
(() => {
    'use strict';

    const insert = (field, text) => {
        // Others may only recognise them when they're apart from the rest
        const before = field.value.slice(0, field.selectionStart);
        const space = before === '' || /\s$/.test(before) ? '' : ' ';
        field.focus();
        field.setRangeText(`${space}${text} `, field.selectionStart, field.selectionEnd, 'end');
        field.dispatchEvent(new Event('input', { bubbles: true }));
    };

    const filter = (picker, query) => {
        for (const section of picker.querySelectorAll('section')) {
            const buttons = [...section.querySelectorAll('button')];
            buttons.forEach(button => { button.hidden = !button.dataset.shortcode.toLowerCase().includes(query); });
            section.hidden = buttons.every(button => button.hidden);
        }
    };

    for (const picker of document.querySelectorAll('.emoji-picker')) {
        const search = picker.querySelector('input');
        const field = picker.closest('form').querySelector('textarea');
        // It isn't part of the note
        search.addEventListener('keydown', event => {
            if (event.key === 'Enter') {
                event.preventDefault();
                picker.querySelector('section:not([hidden]) button:not([hidden])')?.click();
            }
        });
        search.addEventListener('input', () => filter(picker, search.value.trim().replaceAll(':', '').toLowerCase()));
        picker.addEventListener('click', event => {
            const button = event.target.closest('button[data-shortcode]');
            if (button) {
                insert(field, `:${button.dataset.shortcode}:`);
            }
        });
        picker.addEventListener('keydown', event => {
            if (event.key === 'Escape') {
                picker.open = false;
                field.focus();
            }
        });
        document.addEventListener('click', event => {
            if (!picker.contains(event.target)) {
                picker.open = false;
            }
        });
        picker.hidden = false;
    }
})();
