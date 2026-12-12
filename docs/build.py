#!/usr/bin/env python3
"""
Build the documentation: a book for each folder here that has a book.toml, and the page that links to them

Usage: docs/build.py [output folder, by default docs/out]

It needs mdBook <https://rust-lang.github.io/mdBook/> and Python 3.11 or later. To add a book, add its folder: the title,
description and chapters in the page come from its book.toml and SUMMARY.md
"""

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


def main() -> None:
    out = Path(sys.argv[1] if len(sys.argv) > 1 else DOCS / 'out').resolve()
    names = sorted((path.parent.name for path in DOCS.glob('*/book.toml')), key=lambda name: (ORDER.index(name) if name in ORDER else len(ORDER), name))
    menu, books = [], []
    for name in names:
        subprocess.run(['mdbook', 'build', str(DOCS / name), '--dest-dir', str(out / name)], check=True)
        book = tomllib.loads((DOCS / name / 'book.toml').read_text())['book']
        links = ''.join(f'<li><a href="{escape(name)}/{escape(path)}">{escape(title)}</a></li>' for title, path in chapters((DOCS / name / book.get('src', 'src') / 'SUMMARY.md').read_text()))
        label = escape(name.replace('_', ' ').capitalize())
        menu.append(f'<li><a href="{escape(name)}/">{label}</a></li>')
        books.append(f'<section><h2><a href="{escape(name)}/">{label}</a></h2><p>{escape(book.get("description", book["title"]))}</p><ul>{links}</ul></section>')
    logo = re.search(r'<path d="[^"]+"', (DOCS.parent / 'public/assets/icons/logo.svg.twig').read_text())[0] + '/>'
    (out / 'index.html').write_text(Template((DOCS / 'index.html.template').read_text()).substitute(logo=logo, menu='\n'.join(menu), books='\n'.join(books)))
    shutil.copy(DOCS.parent / 'public/favicon.ico', out)

    if broken := broken_links(out):
        sys.exit('Broken links:\n' + '\n'.join(broken))


if __name__ == '__main__':
    main()
