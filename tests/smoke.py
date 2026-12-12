#!/usr/bin/env python3
"""Check that a node that was just installed works, as a browser and as another server would do.

Posts a note with a photo, so only use it with nodes made to be tested.
"""

import argparse
import http.cookiejar
import json
import re
import shlex
import ssl
import struct
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid
import zlib
from html.parser import HTMLParser

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('url', help='such as https://localhost')
parser.add_argument('--user', required=True)
parser.add_argument('--password', required=True)
parser.add_argument('--console', help='command that runs bin/console, to check that the queue is being handled')
parser.add_argument('--streaming', action='store_true', help='check that the streaming service works')
parser.add_argument('--wait', type=int, default=0, help='seconds to wait for the node to answer')
options = parser.parse_args()

BASE = options.url.rstrip('/')
HOST = urllib.parse.urlsplit(BASE).hostname

context = ssl.create_default_context()
context.check_hostname = False  # The certificate is self signed
context.verify_mode = ssl.CERT_NONE
browser = urllib.request.build_opener(
    urllib.request.HTTPSHandler(context=context),
    urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),
)


class Forms(HTMLParser):
    """The forms of a page, with the values that a browser would send"""

    def __init__(self, page):
        super().__init__()
        self.forms, self.select, self.textarea = [], None, None
        self.feed(page)

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'form':
            self.forms.append({'action': attrs.get('action') or '', 'fields': {}, 'buttons': []})
        if not self.forms:
            return
        form, name = self.forms[-1], attrs.get('name')
        if tag == 'button' and name:
            form['buttons'].append(name)
        elif tag == 'input' and name:
            kind = attrs.get('type', 'text')
            if kind == 'submit':
                form['buttons'].append(name)
            elif kind not in ('file', 'checkbox', 'radio') or 'checked' in attrs:
                form['fields'][name] = attrs.get('value') or ''
        elif tag == 'textarea':
            self.textarea = name
            form['fields'][name] = ''
        elif tag == 'select':
            self.select = name
        elif tag == 'option' and self.select and ('selected' in attrs or self.select not in form['fields']):
            form['fields'][self.select] = attrs.get('value') or ''

    def handle_endtag(self, tag):
        if tag == 'select':
            self.select = None
        elif tag == 'textarea':
            self.textarea = None

    def handle_data(self, data):
        if self.textarea:
            self.forms[-1]['fields'][self.textarea] += data


def check(what, condition, details=''):
    print(('ok    ' if condition else 'FAIL  ') + what, flush=True)
    if not condition:
        print(str(details)[:3000], file=sys.stderr)
        sys.exit(1)


def get(path, data=None, headers=None, client=browser):
    request = urllib.request.Request(urllib.parse.urljoin(BASE + '/', path), data=data, headers=headers or {})
    try:
        response = client.open(request, timeout=60)
    except urllib.error.HTTPError as error:
        response = error
    return response, response.read()


def page(path, **kwargs):
    response, body = get(path, **kwargs)
    body = body.decode('utf-8', 'replace')
    check(f'{path} answers', response.status == 200, f'{response.status}\n{body}')
    return response, body


def photo(width=1600, height=1200):
    def chunk(kind, data):
        return struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data))
    rows = b''.join(b'\0' + bytes(v for x in range(width) for v in (x * 255 // width, y * 255 // height, 128)) for y in range(height))
    return b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', width, height, 8, 2, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(rows)) + chunk(b'IEND', b'')


# It may still be starting
limit = time.time() + options.wait
while True:
    try:
        status, body = (lambda r: (r[0].status, r[1]))(get('/feed/public'))
    except (urllib.error.URLError, ConnectionError, TimeoutError) as error:
        status, body = 0, error
    if status == 200 or time.time() >= limit:
        break
    time.sleep(3)
check('The public feed answers', status == 200, f'{status} {body}')

page('/')
_, body = page('/main/login')
styles = [re.search(r'href="([^"]+)"', link).group(1) for link in re.findall(r'<link[^>]+>', body) if re.search('rel=.stylesheet', link)]
check('There are styles', styles, body)
response, _ = page(styles[0])
check('Files are sent by the web server with the correct type', response.headers['Content-Type'].startswith('text/css'), response.headers)

# What other servers ask for
_, body = page('/.well-known/nodeinfo')
_, body = page(json.loads(body)['links'][0]['href'])
check('It is GNU social', 'social' in json.loads(body)['software']['name'].lower(), body)
_, body = page(f'/.well-known/webfinger?resource=acct:{options.user}@{HOST}')
actor = next(link['href'] for link in json.loads(body)['links'] if link['rel'] == 'self' and 'activity+json' in link.get('type', ''))
check('Links use the address of the node', actor.startswith(BASE), body)
_, body = page(actor, headers={'Accept': 'application/activity+json'}, client=urllib.request.build_opener(urllib.request.HTTPSHandler(context=context)))
check('ActivityPub gives the key of the user', 'BEGIN PUBLIC KEY' in json.loads(body)['publicKey']['publicKeyPem'], body)

# What should not be there
for path in ('/social.yaml', '/.env.local', '/../.env.local', '/file/oauth/private.key', '/var/log/prod.log'):
    response, body = get(path)
    check(f'{path} is not public', response.status in (400, 403, 404) and b'PRIVATE KEY' not in body and b'APP_SECRET' not in body, response.status)

# What a user does
_, body = page('/main/login')
form = next(form for form in Forms(body).forms if '_password' in form['fields'])
form['fields'].update({'_username': options.user, '_password': options.password})
response, body = get(form['action'] or '/main/login', data=urllib.parse.urlencode(form['fields']).encode())
check('Login works', response.status == 200 and b'_password' not in body, f'{response.status} {response.url}\n{body.decode()}')

_, body = page('/feed/home')
form = next((form for form in Forms(body).forms if any(name.endswith('[content]') for name in form['fields'])), None)
check('There is a form to post', form, body)
text = f'Smoke test {uuid.uuid4().hex}'
form['fields'][next(name for name in form['fields'] if name.endswith('[content]'))] = text
boundary = uuid.uuid4().hex
parts = [(f'Content-Disposition: form-data; name="{name}"', value.encode()) for name, value in form['fields'].items()]
button = next(name for name in form['buttons'] if name.endswith('[post_note]'))
parts.append((f'Content-Disposition: form-data; name="{button}"', b''))
files = button.replace('[post_note]', '[attachments][]')
parts.append((f'Content-Disposition: form-data; name="{files}"; filename="photo.png"\r\nContent-Type: image/png', photo()))
data = b''.join(f'--{boundary}\r\n{headers}\r\n\r\n'.encode() + value + b'\r\n' for headers, value in parts) + f'--{boundary}--\r\n'.encode()
response, body = get(form['action'] or '/feed/home', data=data, headers={'Content-Type': f'multipart/form-data; boundary={boundary}'})
check('Posting works', response.status == 200, f'{response.status} {response.url}\n{body.decode()}')

_, body = page('/feed/home')
check('The note is in the feed', text in body, body)
thumbnail = re.search(r'(?:src|href)="([^"]*/attachment/[^"]*thumbnail[^"]*)"', body)
check('The photo is in the note', thumbnail, body)
response, body = get(thumbnail.group(1).replace('&amp;', '&'))
check('The photo has a thumbnail, so libvips works', response.status == 200 and response.headers['Content-Type'] == 'image/webp' and len(body) > 100, f'{response.status} {response.headers}\n{body[:2000]}')

if options.streaming:
    for _ in range(30): # It may start after the rest
        if get('/api/v1/streaming/health')[0].status == 200:
            break
        time.sleep(2)
    _, body = page('/api/v1/streaming/health')
    check('Streaming works', body.strip() == 'OK', body)

if options.console:
    for _ in range(30):
        query = "SELECT COUNT(*) AS pending FROM messenger_messages WHERE queue_name <> 'failed'"
        result = subprocess.run([*shlex.split(options.console), 'dbal:run-sql', query], capture_output=True, text=True)
        if result.returncode == 0 and re.search(r'^\s*0\s*$', result.stdout, re.M):
            break
        time.sleep(2)
    else:
        check('The queue is being handled', False, result.stdout + result.stderr)
    check('The queue is being handled', True)
    result = subprocess.run([*shlex.split(options.console), 'dbal:run-sql', "SELECT COUNT(*) AS failed FROM messenger_messages WHERE queue_name = 'failed'"], capture_output=True, text=True)
    check('Nothing in the queue failed', re.search(r'^\s*0\s*$', result.stdout, re.M), result.stdout + result.stderr)
