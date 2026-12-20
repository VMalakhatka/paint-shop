#!/usr/bin/env python3
"""Probe the public homepage once. Exit 0 complete, 1 failed checks, 2 probe error."""
import argparse
import http.client
import json
import re
import signal
import sys
import time
import zlib
from html.parser import HTMLParser
from urllib.parse import parse_qs, urljoin, urlsplit


HOST = 'kreul.com.ua'
SCRIPT = '/wp-content/plugins/lavka-customer-analytics/assets/storefront.js'
VERSION = re.compile(r'[0-9]{1,4}(?:\.[0-9]{1,4}){1,3}')
LIMIT = 1024 * 1024  # Bound both the response and gzip expansion.


def storefront_url(value, path):
    if not isinstance(value, str):
        return None
    url = urlsplit(urljoin('https://' + HOST + '/', value))
    if url.scheme == 'https' and url.netloc.lower() == HOST and url.path == path:
        return url
    return None


def valid_config(cfg):
    # Mirror the storefront boot checks without sending or returning any values.
    return (isinstance(cfg, dict) and isinstance(cfg.get('id'), str)
            and bool(re.fullmatch(r'G-[A-Z0-9]{6,20}', cfg['id']))
            and isinstance(cfg.get('events'), list)
            and isinstance(cfg.get('nonce'), str) and bool(cfg['nonce'].strip())
            and storefront_url(cfg.get('url'), '/wp-admin/admin-ajax.php') is not None)


class Homepage(HTMLParser):
    """Look for actual elements in the guest page, including the end of the document."""
    def __init__(self):
        super().__init__()
        self.html = self.body = self.footer = self.config = False
        self.checks = dict.fromkeys(('footer', 'config', 'script', 'body_end', 'html_end'), False)
        self.skip = []
        self.inline = False
        self.version = None

    def handle_starttag(self, tag, attrs):
        if tag in ('template', 'noscript', 'textarea', 'iframe', 'title'):
            self.skip.append(tag)
        if self.skip:
            return
        if tag == 'html':
            self.html = True
        elif tag == 'body' and self.html:
            self.body = True
        elif tag == 'footer' and self.body:
            self.footer = True
        elif tag == 'script' and self.body:
            data = dict(attrs)
            kind = (data.get('type') or '').strip().lower()
            if kind not in ('', 'text/javascript', 'application/javascript', 'module'):
                return
            if 'src' not in data:
                self.inline = True
                return
            url = storefront_url(data['src'], SCRIPT)
            if not url:
                return
            if self.checks['script']:
                self.checks['single_script'] = False
            self.checks['script'] = True
            self.checks['config'] = self.config  # Must precede the external script.
            ver = parse_qs(url.query, keep_blank_values=True).get('ver', [])
            self.version = ver[0] if len(ver) == 1 and VERSION.fullmatch(ver[0]) else None

    def handle_data(self, data):
        if not self.inline:
            return
        match = re.match(r'\s*(?:(?:/\*|//)\s*<!\[CDATA\[\s*(?:\*/)?\s*)?'
                         r'window\.lavkaAnalyticsConfig\s*=\s*', data)
        if match:
            try:
                cfg, _ = json.JSONDecoder().raw_decode(data, match.end())
                self.config = valid_config(cfg)
            except ValueError:
                self.config = False

    def handle_endtag(self, tag):
        if self.skip:
            if self.skip[-1] == tag:
                self.skip.pop()
            return
        if tag == 'script':
            self.inline = False
        elif tag == 'footer' and self.body and self.footer:
            self.checks['footer'] = True
        elif tag == 'body' and self.body:
            self.checks['body_end'] = True
            self.body = False
        elif tag == 'html' and self.html and self.checks['body_end']:
            self.checks['html_end'] = True


def inspect(response, result, expected):
    if response.status != 200:
        return ['http_status']
    if response.getheader('Content-Type', '').split(';')[0].strip().lower() != 'text/html':
        return ['content_type']
    payload = response.read(LIMIT + 1)
    result['response_bytes'] = len(payload)
    if len(payload) > LIMIT:
        return ['response_limit']
    length = response.getheader('Content-Length')
    if length is not None and str(len(payload)) != length.strip():
        return ['content_length']
    encoding = response.getheader('Content-Encoding', 'identity').strip().lower()
    if encoding == 'gzip':
        decoder = zlib.decompressobj(16 + zlib.MAX_WBITS)
        payload = decoder.decompress(payload, LIMIT + 1)
        if len(payload) > LIMIT:
            return ['html_limit']
        if not decoder.eof or decoder.unused_data:
            return ['invalid_gzip']
    elif encoding != 'identity':
        return ['encoding']
    result['html_bytes'] = len(payload)
    page = Homepage()
    page.feed(payload.decode('utf-8', 'replace'))
    page.close()
    if expected:
        page.checks['version'] = page.version == expected
    result.update(checks=page.checks, version=page.version)
    return [name for name, ok in page.checks.items() if not ok]


def probe(expected=None):
    result = {'utc': time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()), 'ok': False}
    start = time.monotonic()
    code = 2
    try:
        conn = http.client.HTTPSConnection(HOST, timeout=8)
        try:
            conn.request('GET', '/', headers={'User-Agent': 'Lavka-Homepage-Check/1',
                                               'Accept-Encoding': 'gzip', 'Connection': 'close'})
            with conn.getresponse() as response:
                result.update(http=response.status, headers_ms=round((time.monotonic() - start) * 1000))
                result['failures'] = inspect(response, result, expected)
                result['ok'] = not result['failures']
                code = 0 if result['ok'] else 1
        finally:
            conn.close()
    except TimeoutError:
        result['failures'] = ['timeout']
    except http.client.IncompleteRead:
        result['failures'] = ['incomplete_read']
        code = 1
    except (OSError, http.client.HTTPException):
        result['failures'] = ['connection']
    except (ValueError, RecursionError, AssertionError, zlib.error):
        result['failures'] = ['invalid_response']
        code = 1
    result['elapsed_ms'] = round((time.monotonic() - start) * 1000)
    return code, result


def deadline(*_):
    raise TimeoutError


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--expect-version', help='Require this storefront.js version, e.g. 0.14.0')
    args = parser.parse_args()
    if args.expect_version is not None and not VERSION.fullmatch(args.expect_version):
        parser.error('Expected a numeric dotted version')
    if hasattr(signal, 'SIGALRM'):
        signal.signal(signal.SIGALRM, deadline)
        signal.alarm(15)
    status, summary = probe(args.expect_version)
    if hasattr(signal, 'SIGALRM'):
        signal.alarm(0)
    print(json.dumps(summary, sort_keys=True))
    sys.exit(status)
