#!/usr/bin/env python3
"""Read a bounded slice of the existing HTTPS log on the host. Output only totals."""
import argparse
import collections
import datetime
import json
import os
import re
import sys

LOG = '/var/www/virtuals/logs/kreul.com.ua/access_ssl.log'
MIB = 1024 * 1024
MONTHS = 'Jan Feb Mar Apr May Jun Jul Aug Sep Oct Nov Dec'.split()
# Do not capture the client, referer, user-agent or response body.
LINE = re.compile(rb'\[(\d\d/[A-Za-z]{3}/\d{4}):[^\]]+\] "([A-Z]+) ([^ "]+) HTTP/[\d.]+" ([1-5]\d\d) ')
AJAX = re.compile(rb'(?:^|&)wc-ajax=([a-z_]+)(?:&|$)')
CART_LINK = re.compile(rb'(?:^|&)add-to-cart(?:=|&|$)')
PAGE_SIZE = re.compile(rb'(?:^|&)(?:pp|per_page)=[^&]+')
SEARCH = re.compile(rb'(?:^|&)(?:s|catalog_search)=[^&]+')
FILTER = re.compile(rb'(?:^|&)(?:brand|unit|location|in_stock|min_price|max_price|orderby)=[^&]+')
ACTIONS = {b'checkout': 'submit', b'update_order_review': 'recalculate',
           b'add_to_cart': 'add', b'remove_from_cart': 'remove'}
PATHS = {b'/cart_lh_klassick': 'cart', b'/checkout': 'checkout', b'': 'shop'}
SITEMAP = re.compile(rb'/[a-z0-9._-]{0,40}sitemap[a-z0-9._-]{0,30}\.xml', re.I)


def missing_catalog_page(target):
    """Fixed labels only. Never return the requested path, query, slug or page number."""
    path = target.partition(b'?')[0].rstrip(b'/')
    if path.startswith(b'/p/'):
        return 'product' if path.count(b'/') == 2 else 'product_nested'
    if path.startswith(b'/category/'):
        return 'category_pagination' if re.search(rb'/page/[0-9]+$', path) else 'category'
    if SITEMAP.fullmatch(path):
        return 'sitemap'


def route(method, target):
    path, _, query = target.partition(b'?')
    if not path.startswith(b'/') or path.startswith(b'//'):
        return
    path = path.rstrip(b'/')
    ajax = AJAX.search(query)
    if ajax:
        if method == b'POST':
            return ACTIONS.get(ajax[1])
        return
    if path == b'/checkout' and method == b'POST':
        return 'checkout_post'
    if method != b'GET':
        return
    if SITEMAP.fullmatch(path):
        return 'sitemap'
    if path.startswith(b'/checkout/order-pay/'):
        return 'payment_page'
    if path.startswith(b'/checkout/order-received/'):
        return 'receipt_page'
    if path == b'' or path.startswith(b'/category/'):
        if SEARCH.search(query):
            return 'search'
        if FILTER.search(query):
            return 'filter'
    if path.startswith(b'/p/'):
        return 'product'
    if path.startswith(b'/category/'):
        return 'category'
    return PATHS.get(path)


def summarize(stream, end, days, max_bytes):
    start = end - datetime.timedelta(days=days - 1)
    dates = set()
    for i in range(days):
        d = start + datetime.timedelta(days=i)
        dates.add(('%02d/%s/%04d' % (d.day, MONTHS[d.month-1], d.year)).encode('ascii'))
    totals = collections.defaultdict(collections.Counter)
    missing = collections.Counter()
    variants = collections.defaultdict(collections.Counter)
    stop = stream.seek(0, os.SEEK_END)
    offset = max(0, stop - max_bytes)
    stream.seek(offset)
    if offset:
        stream.readline(65536)  # discard a partial record
    first = last = None
    hits = set()
    skipped = 0
    remaining = stop - stream.tell()
    while remaining > 0:
        line = stream.readline(min(65536, remaining))
        remaining -= len(line)
        if not line:
            break
        if not line.endswith(b'\n'):
            skipped += 1
            while line and not line.endswith(b'\n') and remaining > 0:
                line = stream.readline(min(65536, remaining))
                remaining -= len(line)
            continue
        match = LINE.search(line)
        if not match:
            skipped += 1
            continue
        day = match[1]
        first = first or day
        last = day
        if day not in dates:
            continue
        hits.add(day)
        # A separate breakdown, not extra requests in routes. No URLs, identifiers or query values.
        kind = None
        if match[2] in (b'GET', b'HEAD') and match[3].startswith((b'/category/', b'/p/', b'/brand/')):
            path, _, query = match[3].partition(b'?')
            cart = CART_LINK.search(query)
            if path.startswith(b'/category/'):
                size = PAGE_SIZE.search(query)
                kind = ('add_size' if size else 'add') if cart else ('size' if size else 'other')
            elif cart:
                kind = 'product_add' if path.startswith(b'/p/') else 'brand_add'
        if kind:
            result = variants[kind]
            result['requests'] += 1
            status = int(match[4])
            result[str(status // 100) + 'xx'] += 1
            if status in (302, 410, 503):
                result[str(status)] += 1
        bucket = route(match[2], match[3])
        if not bucket:
            continue
        status = int(match[4])
        group = totals[bucket]
        group['requests'] += 1
        group[str(status // 100) + 'xx'] += 1
        if status in (404, 429):
            group[str(status)] += 1
        if status == 404 and match[2] == b'GET':
            kind = missing_catalog_page(match[3])
            if kind:
                missing[kind] += 1

    def date_label(value):
        return value.decode('ascii') if value else None

    return {'start': start.isoformat(), 'end': end.isoformat(), 'days_seen': len(hits),
            'first_scanned': date_label(first), 'last_scanned': date_label(last),
            'check_coverage': hits != dates or first is None or first in dates or last in dates,
            'scan_bytes': stop - offset, 'unparsed_in_scan': skipped, 'routes': totals,
            'catalog_404': missing, 'catalog_variants': variants}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--end', help='Last full day YYYY-MM-DD, using the log host calendar')
    parser.add_argument('--days', type=int, default=7)
    parser.add_argument('--max-mib', type=int, default=96)
    args = parser.parse_args()
    today = datetime.date.today()
    try:
        end = datetime.datetime.strptime(args.end, '%Y-%m-%d').date() if args.end else today - datetime.timedelta(days=1)
    except ValueError:
        parser.error('Invalid end date')
    if end >= today or not 1 <= args.days <= 31 or not 1 <= args.max_mib <= 128:
        parser.error('Use completed days, 1..31 days and a 1..128 MiB limit')
    with open(LOG, 'rb', buffering=256 * 1024) as stream:
        result = summarize(stream, end, args.days, args.max_mib * MIB)
    print(json.dumps(result, sort_keys=True))
    return 2 if result['check_coverage'] else 0


if __name__ == '__main__':
    sys.exit(main())
