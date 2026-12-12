#!/usr/bin/env node
// Makes the lists of standard emojis of the picker from those of https://emojibase.dev
//
// Usage: npm pack emojibase-data && tar xf emojibase-data-*.tgz && node build_emojis.mjs package

import fs from 'node:fs';
import path from 'node:path';

const LANGUAGES = ['en', 'ko'];
const COMPONENTS = 2; // Skin tones and hair, which aren't used on their own
const OLD = 14; // Everyone has those up to this version of Unicode Emoji

const source = process.argv[2];
const target = path.join(import.meta.dirname, '../../../public/plugins/CustomEmoji/assets/data');
const read = (language, file) => JSON.parse(fs.readFileSync(path.join(source, language, file), 'utf8'));

const english = new Map(read('en', 'data.json').map(emoji => [emoji.hexcode, emoji]));

for (const language of LANGUAGES) {
    const data = read(language, 'data.json').sort((a, b) => a.order - b.order);
    const groups = read(language, 'messages.json').groups
        .filter(group => group.order !== COMPONENTS)
        .map(group => ({
            name: group.message[0].toUpperCase() + group.message.slice(1),
            // Its characters, name, what else to find it by, version if it's recent, and each skin tone if it has them
            emojis: data.filter(emoji => emoji.group === group.order).map(emoji => {
                const other = english.get(emoji.hexcode);
                const words = new Set([...(emoji.tags ?? []), other.label, ...(other.tags ?? [])]);
                words.delete(emoji.label);
                const tones = (emoji.skins ?? []).filter(skin => !Array.isArray(skin.tone)).sort((a, b) => a.tone - b.tone).map(skin => skin.emoji);
                const result = [emoji.emoji, emoji.label, [...words].join(' '), emoji.version > OLD ? emoji.version : 0];
                return tones.length === 5 ? [...result, tones] : result;
            }),
        }));
    fs.writeFileSync(path.join(target, `${language}.json`), JSON.stringify(groups) + '\n');
}
fs.copyFileSync(path.join(source, 'LICENSE'), path.join(target, 'LICENSE'));
