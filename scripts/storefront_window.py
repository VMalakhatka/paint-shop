#!/usr/bin/env python3
"""Compare bounded, read-only host logs around one completed storefront release. Python 3.6+."""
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
FCGI = re.compile(rb'\b(AH00957|AH01079|AH01075|AH01068|AH01067|AH01070):')
ADD = re.compile(rb'(?:^|&)add-to-cart(?:=|&|$)')
SIZE = re.compile(rb'(?:^|&)(?:pp|per_page)=[^&]+')
AJAX = re.compile(rb'(?:^|&)wc-ajax=(add_to_cart|checkout|update_order_review)(?:&|$)')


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


def http(group, method, uri, code):
    group['requests'] += 1
    if code == b'503':
        group['503'] += 1
    if code.startswith(b'5'):
        group['5xx'] += 1
    path, _, query = uri.partition(b'?')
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


def scan(stream, intervals, cap, is_error=False):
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
            code = FCGI.search(line)
            if not code:
                continue
        for key, (a, b) in intervals.items():
            if a <= ts < b:
                if is_error:
                    name = code[1].decode()
                    totals[key][name] += 1
                    if re.search(rb'timed out|timeout|\(110\)', line[:code.end()], re.I):
                        totals[key][name + '_timeout'] += 1
                else:
                    http(totals[key], match[4], match[5], match[6])
    return {'totals': totals, 'unparsed': malformed,
            'check_start': [k for k, (a, _) in intervals.items() if first is None or first >= a],
            'last_log_minute_utc': stamp(last - last % 60) if last is not None else None}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for key in ('start', 'end'):
        parser.add_argument('--' + key, required=True, help='Deployment ' + key + ' in UTC YYYY-MM-DDTHH:MM:SSZ')
    parser.add_argument('--max-mib', type=int, default=64)
    args = parser.parse_args()
    if not 1 <= args.max_mib <= 128:
        parser.error('Use 1..128 MiB')
    try:
        bounds = [calendar.timegm(time.strptime(t, STAMP)) for t in (args.start, args.end)]
        intervals = windows(bounds[0], bounds[1], int(time.time()))
    except ValueError as exc:
        parser.error(str(exc))
    report = {'utc': {k: [stamp(a), stamp(b)] for k, (a, b) in intervals.items()}}
    for label, size in [('access', args.max_mib), ('error', min(16, args.max_mib))]:
        with open(os.path.join(LOG_DIR, label + '_ssl.log'), 'rb', buffering=262144) as stream:
            report[label] = scan(stream, intervals, size * 1024 * 1024, label == 'error')
    print(json.dumps(report, sort_keys=True))


if __name__ == '__main__':
    main()
