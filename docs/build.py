#!/usr/bin/env python3
"""
Build the documentation: a book for each folder here that has a book.toml, and the page that links to them. The same for
each language, which are the folders that have an index.toml

Usage: docs/build.py [output folder, by default docs/out]

It needs mdBook <https://rust-lang.github.io/mdBook/> and Python 3.11 or later. To add a book, add its folder: the title,
description and chapters in the page come from its book.toml and SUMMARY.md. In each language, the books and their pages have
to be called as the ones in English, as that's how they're linked
"""

import json
import os
import re
import shutil
import subprocess
import sys
import tomllib
from html import escape
from html.parser import HTMLParser
from pathlib import Path
from string import Template
from urllib.parse import unquote, urlsplit

DOCS = Path(__file__).resolve().parent
# Any other goes after these
ORDER = ['user', 'administrator', 'developer', 'designer']


def chapters(summary: str) -> list[tuple[str, str]]:
    """The main chapters, or those inside of the ones that are only a title"""
    result, title_indent = [], None
    for line in summary.splitlines():
        match = re.match(r'(\s*)[-*] \[(.+?)\]\((.*?)\)', line)
        if not match:
            continue
        indent, title, path = len(match[1]), match[2], match[3]
        if title_indent is not None and indent <= title_indent:
            title_indent = None
        if indent == 0 and not path:
            title_indent = indent
        elif path and (indent == 0 or title_indent is not None):
            result.append((title, re.sub(r'\.md$', '.html', path.removeprefix('./'))))
    return result


class Links(HTMLParser):
    def __init__(self):
        super().__init__()
        self.links, self.ids = [], set()

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        self.ids.update(filter(None, (attrs.get('id'), attrs.get('name'))))
        if link := attrs.get('href' if tag in ('a', 'link') else 'src'):
            self.links.append(link)


def broken_links(out: Path) -> list[str]:
    pages = {}
    for path in out.rglob('*.html'):
        pages[path] = Links()
        pages[path].feed(path.read_text())
    result = []
    for path, page in pages.items():
        if path.name in ('404.html', 'print.html', 'toc.html'):
            continue # Their links are relative to somewhere else
        for link in page.links:
            url = urlsplit(link)
            if url.scheme or url.netloc:
                continue
            target = (path.parent / unquote(url.path)).resolve() if url.path else path
            if target.is_dir():
                target /= 'index.html'
            if link.startswith('/') or not target.exists() or (url.fragment and target in pages and unquote(url.fragment) not in pages[target].ids):
                result.append(f'{path.relative_to(out)}: {link}')
    return sorted(set(result))


def add_to_search(out: Path) -> None:
    """mdBook only indexes words in the latin alphabet, so add the others. They're found by how they start"""
    for path in out.glob('searchindex-*.js'):
        prefix, data, suffix = re.fullmatch(r"(.*?JSON\.parse\(')(.*)('\).*)", path.read_text(), re.S).groups()
        config = json.loads(re.sub(r"\\(['\\])", r'\1', data))
        index = config['index']
        index['pipeline'].remove('trimmer') # It removes them from what's searched
        store = index['documentStore']
        for ref, document in store['docs'].items():
            for field, tree in index['index'].items():
                words = [word.strip('_') for word in re.findall(r'\w+', document[field].lower()) if not word.isascii()]
                store['docInfo'][ref][field] = store['docInfo'][ref].get(field, 0) + len(words)
                for word in filter(None, set(words)):
                    node = tree['root']
                    for character in word:
                        node = node.setdefault(character, {'docs': {}, 'df': 0})
                    if ref not in node['docs']:
                        node['docs'][ref] = {'tf': words.count(word) ** 0.5}
                        node['df'] += 1
        data = re.sub(r"(['\\])", r'\\\1', json.dumps(config, ensure_ascii=False, separators=(',', ':')))
        path.write_text(prefix + data + suffix)


STYLE = """<style>
.language { display: inline-block; position: relative; }
.language summary { cursor: pointer; list-style: none; padding: 0 8px; color: var(--icons); font-size: 1.4rem; }
.language summary::-webkit-details-marker { display: none; }
.language summary:hover { color: var(--icons-hover); }
.language ul { position: absolute; inset-inline-end: 0; margin: 0; padding: 0; list-style: none; line-height: 1.5; font-size: 1.4rem; min-width: 10rem; background: var(--bg); border: 1px solid var(--theme-popup-border); border-radius: 4px; z-index: 1000; }
.language li a { display: block; margin: 0; padding: 6px 14px; color: var(--fg); text-decoration: none; }
.language li a:hover { background: var(--theme-hover); }
.language [aria-current] { font-weight: 600; }
@media print { .language { display: none; } }
</style>
"""


def add_languages(out: Path, folder: Path, languages: list[dict], language: dict) -> None:
    """A menu in each page with the same one in the other languages, or with the start of the book if it isn't there"""
    texts = language.get('mdbook', {})
    here = out / language['folder'] / folder
    for path in here.rglob('*.html'):
        if path.name in ('404.html', 'toc.html'):
            continue
        items, alternate = [], []
        for other in languages:
            target = out / other['folder'] / folder / path.relative_to(here)
            exists = target.exists()
            link = escape(os.path.relpath(target if exists else out / other['folder'] / folder / 'index.html', path.parent))
            current = ' aria-current="true"' if other is language else ''
            items.append(f'<li><a href="{link}" lang="{other["language"]}" hreflang="{other["language"]}"{current}>{escape(other["name"])}</a></li>')
            if exists:
                alternate.append(f'<link rel="alternate" hreflang="{other["language"]}" href="{link}">\n')
        choose = escape(language['choose'])
        menu = f'<details class="language"><summary title="{choose}" aria-label="{choose}: {escape(language["name"])}">{escape(language["name"])}</summary><ul>{"".join(items)}</ul></details>\n'
        page = path.read_text()
        for text, translation in texts.items():
            page = re.sub(f'(title="|aria-label="|placeholder="|class="theme"[^>]*>){re.escape(text)}(?=["<])', lambda match: match[1] + escape(translation), page)
        page, buttons = re.subn(r'(<div class="right-buttons">\s*)', lambda match: match[1] + menu, page, count=1)
        if buttons != 1:
            sys.exit(f"{path}: There's nowhere to put the languages, mdBook may have changed")
        path.write_text(page.replace('</head>', ''.join(alternate) + STYLE + '</head>', 1))


def build(out: Path, source: Path, languages: list[dict], language: dict) -> None:
    """The books of a language, and its page"""
    names = sorted((path.parent.name for path in source.glob('*/book.toml')), key=lambda name: (ORDER.index(name) if name in ORDER else len(ORDER), name))
    menu, books = [], []
    for name in names:
        subprocess.run(['mdbook', 'build', str(source / name), '--dest-dir', str(out / name)], check=True)
        if language['language'] != 'en':
            add_to_search(out / name)
        book = tomllib.loads((source / name / 'book.toml').read_text())['book']
        links = ''.join(f'<li><a href="{escape(name)}/{escape(path)}">{escape(title)}</a></li>' for title, path in chapters((source / name / book.get('src', 'src') / 'SUMMARY.md').read_text()))
        label = escape(language.get('books', {}).get(name, name.replace('_', ' ').capitalize()))
        menu.append(f'<li><a href="{escape(name)}/">{label}</a></li>')
        books.append(f'<section><h2><a href="{escape(name)}/">{label}</a></h2><p>{escape(book.get("description", book["title"]))}</p><ul>{links}</ul></section>')
    logo = re.search(r'<path d="[^"]+"', (DOCS.parent / 'public/assets/icons/logo.svg.twig').read_text())[0] + '/>'
    root = '../' if language['folder'] else './'
    current = ' aria-current="true"'
    links = [(other, './' if other is language else f'{root}{other["folder"]}/' if other['folder'] else root) for other in languages]
    (out / 'index.html').write_text(Template((DOCS / 'index.html.template').read_text()).substitute(
        {key: value for key, value in language.items() if isinstance(value, str)},
        logo=logo, menu='\n'.join(menu), books='\n'.join(books), root=root,
        alternate='\n'.join(f'    <link rel="alternate" hreflang="{other["language"]}" href="{link}">' for other, link in links),
        languages='\n'.join(f'<li><a href="{link}" lang="{other["language"]}" hreflang="{other["language"]}"{current if other is language else ""}>{escape(other["name"])}</a></li>' for other, link in links),
    ))


def check_translation(source: Path) -> None:
    """Say what's missing, which isn't an error as someone else may be the one to translate it"""
    for original in sorted(DOCS.glob('*/src/**/*.md')):
        if not (source / original.relative_to(DOCS)).exists():
            print(f"Missing translation: {(source / original.relative_to(DOCS)).relative_to(DOCS)}", file=sys.stderr)


def main() -> None:
    out = Path(sys.argv[1] if len(sys.argv) > 1 else DOCS / 'out').resolve()
    sources = [DOCS, *sorted(path.parent for path in DOCS.glob('*/index.toml'))]
    languages = [{**tomllib.loads((source / 'index.toml').read_text()), 'folder': '' if source == DOCS else source.name} for source in sources]
    for source, language in zip(sources, languages):
        build(out / language['folder'], source, languages, language)
        if source != DOCS:
            check_translation(source)
    for source, language in zip(sources, languages):
        for path in source.glob('*/book.toml'):
            add_languages(out, Path(path.parent.name), languages, language)
    shutil.copy(DOCS.parent / 'public/favicon.ico', out)

    if broken := broken_links(out):
        sys.exit('Broken links:\n' + '\n'.join(broken))


if __name__ == '__main__':
    main()
