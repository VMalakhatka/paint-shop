#!/usr/bin/env python3
"""Read bounded HTTPS logs for recent hours or a completed storefront release. Python 3.6+."""
import argparse
import calendar
import collections
import datetime
import functools
import json
import os
import re
import time

LOG_DIR = '/var/www/virtuals/logs/kreul.com.ua'
DAY = 86400
STAMP = '%Y-%m-%dT%H:%M:%SZ'
ACCESS = re.compile(rb'\[(\d\d/[A-Za-z]{3}/\d{4}:\d\d:\d\d):(\d\d) ([+-]\d{4})\] "([A-Z]+) ([^ "]+) HTTP/[\d.]+" ([1-5]\d\d) ')
ERROR = re.compile(rb'^\[\w+ (\w+ +\d+ \d\d:\d\d):(\d\d)(?:\.\d+)? (\d{4})\]')
APACHE_CODE = re.compile(rb'\b(AH\d{5}):')
FCGI = {b'AH00957', b'AH01079', b'AH01075', b'AH01068', b'AH01067',
        b'AH01069', b'AH01070', b'AH01072'}
TIMEOUT = re.compile(rb'timed out|timeout|\(110\)', re.I)
INVALID_ARGUMENT = re.compile(rb'invalid argument|\(22\)', re.I)
VERSION = re.compile(rb'\s*Got bogus version (\d{1,3})\b')
ADD = re.compile(rb'(?:^|&)add-to-cart(?:=|&|$)')
SIZE = re.compile(rb'(?:^|&)(?:pp|per_page)=[^&]+')
AJAX = re.compile(rb'(?:^|&)wc-ajax=(add_to_cart|checkout|update_order_review)(?:&|$)')
REPORT = re.compile(rb'(?:^|&)page=lca-checkout-funnel(?:&|$)')
REST = re.compile(rb'(?:^|&)rest_route=')
STATIC = re.compile(rb'\.(?:avif|bmp|css|eot|gif|ico|jpe?g|js|mjs|map|mp[34]|otf|pdf|png|svgz?|ttf|webm|webp|woff2?|zip)$', re.I)


def stamp(ts):
    return time.strftime(STAMP, time.gmtime(ts))


def windows(start, end, now):
    if not 0 <= end - start < DAY or now <= end:
        raise ValueError('Check deployment timestamps and host clock')
    intervals = {'before': (start - DAY, start), 'day1': (end, min(now, end + DAY))}
    if now < end + DAY:
        intervals['before_same_duration'] = (start - DAY, start - DAY + now - end)
    if now > end + DAY:
        intervals['day2'] = (end + DAY, min(now, end + 2 * DAY))
    return intervals


@functools.lru_cache(maxsize=16384)
def minute(raw, zone, is_error):
    if is_error:
        # Apache error timestamps use the log host's own local timezone.
        return int(time.mktime(time.strptime((raw + b' ' + zone).decode('ascii'), '%b %d %H:%M %Y')))
    tm = datetime.datetime.strptime((raw + b' ' + zone).decode('ascii'), '%d/%b/%Y:%H:%M %z')
    return int(tm.timestamp())


def tail(stream, cap):
    end = stream.seek(0, os.SEEK_END)
    offset = max(0, end - cap)
    stream.seek(offset)
    partial = bool(offset)
    while stream.tell() < end:
        line = stream.readline(min(65536, end - stream.tell()))
        if not line:
            break
        if not partial and line.endswith(b'\n'):
            yield line
        partial = not line.endswith(b'\n')


def http(group, method, uri, code, row=None):
    group['requests'] += 1
    if code == b'503':
        group['503'] += 1
    if code.startswith(b'5'):
        group['5xx'] += 1
    path, _, query = uri.partition(b'?')
    if row is not None:
        route = request_class(method, path, query)
        row['requests'] += 1
        row['requests_' + route] += 1
        if code.startswith(b'5'):
            row['5xx'] += 1
            row['5xx_' + route] += 1
            if code == b'503':
                row['503'] += 1
                row['503_' + route] += 1
    if method in (b'GET', b'HEAD'):
        category = path.startswith(b'/category/')
        if not (category or path.startswith((b'/p/', b'/brand/'))):
            return
        if category:
            group['category'] += 1
            if code == b'503':
                group['category_503'] += 1
        if ADD.search(query):
            group['legacy'] += 1
            group['legacy_' + (code.decode() if code in (b'302', b'410', b'503') else 'other')] += 1
            if category:
                group['category_add'] += 1
                if SIZE.search(query):
                    group['category_add_size'] += 1
        elif category and SIZE.search(query):
            group['category_size'] += 1
    elif method == b'POST':
        match = AJAX.search(query)
        key = match[1].decode() if match else ('checkout_form' if path.rstrip(b'/') == b'/checkout' else None)
        if key:
            group[key] += 1
            if not code.startswith(b'2'):
                group[key + '_non2xx'] += 1


def request_class(method, path, query):
    """Fixed labels only. No path, parameter value or customer identifier survives."""
    if path.rstrip(b'/') == b'/xmlrpc.php':
        return 'xmlrpc'
    if path == b'/wp-json' or path.startswith(b'/wp-json/') or (path in (b'/', b'/index.php') and REST.search(query)):
        return 'wp_json'
    if STATIC.search(path):
        return 'static_file'
    if path == b'/wp-admin/admin.php' and REPORT.search(query):
        return 'device_report'
    if path == b'/wp-admin/admin-ajax.php':
        return 'admin_ajax'
    if path.startswith(b'/wp-admin/'):
        return 'admin'
    if path == b'/wp-cron.php':
        return 'cron'
    if method == b'POST':
        ajax = AJAX.search(query)
        if ajax:
            return ajax[1].decode()
    if method in (b'GET', b'HEAD') and path.startswith((b'/category/', b'/p/', b'/brand/')) and ADD.search(query):
        return 'legacy'
    if path.startswith(b'/category/'):
        return 'category'
    if path.startswith(b'/p/'):
        return 'product'
    if path.rstrip(b'/') == b'/cart_lh_klassick':
        return 'cart'
    if path.rstrip(b'/') == b'/checkout' or path.startswith(b'/checkout/'):
        return 'checkout_page'
    if path == b'/':
        return 'root'
    if path.lower().endswith(b'.php'):
        return 'php_file'
    return 'other'


def homepage_size_band(n):
    """Fixed byte ranges, not health verdicts. Normal HTML may now be below 128 KiB."""
    if n is None:
        return 'unknown'
    if n < 114680:
        return 'under_114680'
    # Keep recurring log sizes separate from a complete compact (~125,000 byte) page.
    if n == 114680:
        return 'exact_114680'
    if n < 122872:
        return '114681_to_122871'
    if n == 122872:
        return 'exact_122872'
    return '122873_to_131071' if n < 131072 else 'at_least_131072'


def fastcgi_summary(minutes):
    """Compare UTC minute bins. Access and error clocks do not identify the same request."""
    overlap = collections.Counter(minutes=0)
    all_requests = collections.Counter()
    all_failed = collections.Counter()
    unavailable = collections.Counter()
    affected = collections.Counter()
    peaks = []
    homepage = {"with_AH01068": collections.Counter(), "other_minutes": collections.Counter()}
    bands = {group: collections.Counter() for group in homepage}
    for ts, row in minutes.items():
        all_requests.update({k[9:]: v for k, v in row.items() if k.startswith('requests_')})
        all_failed.update({k[4:]: v for k, v in row.items() if k.startswith('5xx_')})
        unavailable.update({k[4:]: v for k, v in row.items() if k.startswith('503_')})
        group = 'with_AH01068' if row['AH01068'] else 'other_minutes'
        homepage[group].update({k[5:]: v for k, v in row.items() if k.startswith('home_')})
        bands[group].update({k[5:]: v for k, v in row.items() if k.startswith('band_')})
        if not row['AH01068']:
            continue
        affected.update({k: v for k, v in row.items() if not k.startswith('band_')})
        overlap['minutes'] += 1
        overlap['without_access_records'] += int(not row['requests'])
        overlap['with_5xx'] += int(bool(row['5xx']))
        overlap['with_connection_errors'] += int(bool(row['AH00957'] or row['AH01079']))
        overlap['with_timeout'] += int(bool(row['timeouts']))
        peaks.append((ts, row))
    # Do not publish a timeline of individual routes. Return at most three peak minutes.
    peaks.sort(key=lambda pair: (-pair[1]['AH01068'], -pair[1]['5xx'], pair[0]))
    top = []
    for ts, row in peaks[:3]:
        peak = {k: v for k, v in row.items() if k in ('requests', '5xx', '503', 'timeouts') or k.startswith('AH')}
        peak['utc'] = stamp(ts)
        top.append(peak)
    return {'requests_by_route': all_requests, '5xx_by_route': all_failed, '503_by_route': unavailable,
            'homepage_get_200_bytes': homepage, 'homepage_get_200_size_bands': bands,
            'AH01068_minutes': overlap, 'totals_in_AH01068_minutes': affected, 'peak_minutes': top}


def scan(stream, intervals, cap, is_error=False, minutes=None):
    first = last = None
    malformed = 0
    totals = {key: collections.Counter() for key in intervals}
    regex = ERROR if is_error else ACCESS
    for line in tail(stream, cap):
        match = regex.search(line)
        if not match:
            malformed += 1
            continue
        try:
            ts = minute(match[1], match[3], is_error) + int(match[2])
        except (ValueError, OverflowError):
            malformed += 1
            continue
        if first is None:
            first = ts
        last = ts
        if is_error:
            # Only the first server code, never a lookalike in PHP stderr or a referrer.
            message = line[:1024].split(b', referer:', 1)[0]
            code = APACHE_CODE.search(message)
            if not code or code[1] not in FCGI:
                continue
            name = code[1].decode()
            timeout = TIMEOUT.search(message, 0, code.start())
            invalid = name == 'AH01075' and INVALID_ARGUMENT.search(message, 0, code.start())
        for key, (a, b) in intervals.items():
            if a <= ts < b:
                row = minutes[key][ts - ts % 60] if minutes is not None else None
                if is_error:
                    totals[key][name] += 1
                    if timeout:
                        totals[key][name + '_timeout'] += 1
                    if invalid:
                        totals[key]['AH01075_invalid_argument'] += 1
                    if row is not None:
                        row[name] += 1
                        if timeout:
                            row['timeouts'] += 1
                        if invalid:
                            row['AH01075_invalid_argument'] += 1
                        if name == 'AH01068':
                            version = VERSION.match(message, code.end())
                            if version:
                                row['version_zero' if int(version[1]) == 0 else 'version_nonzero'] += 1
                else:
                    http(totals[key], match[4], match[5], match[6], row)
                    # Compare only the literal GET / 200 size field. Headers, client,
                    # query strings and URLs are never stored. Size alone cannot
                    # establish truncation (compression, user role and locale vary).
                    if row is not None and (match[4], match[5], match[6]) == (b'GET', b'/', b'200'):
                        size = re.match(rb'([0-9]{1,12})(?:\s|$)', line[match.end():match.end()+14])
                        n = int(size[1]) if size else None
                        label = 'unknown' if n is None else ('under_128KiB' if n < 131072 else 'at_least_128KiB')
                        row['home_' + label] += 1
                        row['band_' + homepage_size_band(n)] += 1
    return {'totals': totals, 'unparsed': malformed,
            'check_start': [k for k, (a, _) in intervals.items() if first is None or first >= a],
            'last_log_minute_utc': stamp(last - last % 60) if last is not None else None}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for key in ('start', 'end'):
        parser.add_argument('--' + key, help='Deployment ' + key + ' in UTC YYYY-MM-DDTHH:MM:SSZ')
    parser.add_argument('--last-hours', type=int, help='Recent hours (1..48) instead of --start and --end')
    parser.add_argument('--fastcgi', action='store_true', help='Compare UTC minutes, without request attribution')
    parser.add_argument('--max-mib', type=int, default=64)
    args = parser.parse_args()
    if not 1 <= args.max_mib <= 128:
        parser.error('Use 1..128 MiB')
    now = int(time.time())
    if args.last_hours is not None:
        if args.start is not None or args.end is not None or not 1 <= args.last_hours <= 48:
            parser.error('Use --last-hours 1..48 without deployment timestamps')
        intervals = {'recent': (now - args.last_hours * 3600, now)}
    else:
        if not args.start or not args.end:
            parser.error('Use --last-hours or both --start and --end')
        try:
            bounds = [calendar.timegm(time.strptime(t, STAMP)) for t in (args.start, args.end)]
            intervals = windows(bounds[0], bounds[1], now)
        except ValueError as exc:
            parser.error(str(exc))
    report = {'utc': {k: [stamp(a), stamp(b)] for k, (a, b) in intervals.items()}}
    minutes = {k: collections.defaultdict(collections.Counter) for k in intervals} if args.fastcgi else None
    for label, size in [('access', args.max_mib), ('error', min(16, args.max_mib))]:
        with open(os.path.join(LOG_DIR, label + '_ssl.log'), 'rb', buffering=262144) as stream:
            report[label] = scan(stream, intervals, size * 1024 * 1024, label == 'error', minutes)
    if minutes is not None:
        report['fastcgi'] = {k: fastcgi_summary(rows) for k, rows in minutes.items()}
    print(json.dumps(report, sort_keys=True))


if __name__ == '__main__':
    main()
