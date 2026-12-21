"""Synthetic fixtures only. No raw fields or line contents in the report."""
import calendar
import contextlib
import io
import json
import sys
import time
import unittest
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import storefront_window as window

T = calendar.timegm((2026, 12, 19, 10, 4, 18))


def hit(t, path='/category/private/', status=200, method='GET'):
    stamp = time.strftime('%d/%b/%Y:%H:%M:%S', time.gmtime(t + 3600))
    return ('192.0.2.1 - - [%s +0100] "%s %s HTTP/1.1" %d 123\n' %
            (stamp, method, path, status)).encode()


def error(t, detail='AH01068: Got bogus version 0'):
    label = time.strftime('%a %b %d %H:%M:%S.123456 %Y', time.localtime(t))
    return ('[%s] [proxy_fcgi:error] [pid 98765] [client 192.0.2.1:12345] %s\n' %
            (label, detail)).encode()


def run_report(argv, access, errors):
    out = io.StringIO()
    with mock.patch.object(sys, 'argv', ['storefront_window.py'] + argv), \
            mock.patch.object(time, 'time', return_value=T + 3600), \
            mock.patch('builtins.open', side_effect=[io.BytesIO(access), io.BytesIO(errors)]), \
            contextlib.redirect_stdout(out):
        window.main()
    return json.loads(out.getvalue())


class WindowTest(unittest.TestCase):
    def test_homepage_sizes_only_for_literal_root(self):
        access = (hit(T, '/').replace(b'200 123', b'200 114680') + hit(T+1, '/?private=1')
                  + hit(T+1, '/', 503) + hit(T+1, '/', method='HEAD')
                  + hit(T+60, '/').replace(b'200 123', b'200 159211')
                  + hit(T+61, '/').replace(b'200 123', b'200 -'))
        data = run_report(['--last-hours', '1', '--fastcgi'], access, error(T))
        self.assertEqual(data['fastcgi']['recent']['homepage_get_200_bytes'], {
            'with_AH01068': {'under_128KiB': 1},
            'other_minutes': {'at_least_128KiB': 1, 'unknown': 1}})
        self.assertNotIn('private', json.dumps(data))

    def test_homepage_bands_distinguish_compact_pages_and_keep_legacy_totals(self):
        sizes = [8192, 114679, 114680, 114681, 122871, 122872, 122873, 125000, 131071, 131072, 159227, '-']
        samples = b''.join(hit(T + i, '/').replace(b'200 123', ('200 %s' % n).encode())
                           for i, n in enumerate(sizes))
        samples += hit(T+14, '/?private=1') + hit(T+15, '/', 503) + hit(T+16, '/', method='HEAD')
        samples += hit(T+60, '/').replace(b'200 123', b'200 125000')
        data = run_report(['--last-hours', '1', '--fastcgi'], samples, error(T))
        report = data['fastcgi']['recent']
        self.assertEqual(report['homepage_get_200_size_bands'], {
            'with_AH01068': {'under_114680': 2, 'exact_114680': 1, '114681_to_122871': 2,
                             'exact_122872': 1, '122873_to_131071': 3, 'at_least_131072': 2, 'unknown': 1},
            'other_minutes': {'122873_to_131071': 1}})
        self.assertEqual(report['homepage_get_200_bytes'], {
            'with_AH01068': {'under_128KiB': 9, 'at_least_128KiB': 2, 'unknown': 1},
            'other_minutes': {'under_128KiB': 1}})
        self.assertFalse(any(k.startswith('band_') for k in report['totals_in_AH01068_minutes']))
        self.assertNotIn('private', json.dumps(data))

    def test_partial_and_complete(self):
        partial = window.windows(T-25, T, T+120)
        self.assertEqual(partial['day1'], (T, T+120))
        self.assertEqual(partial['before_same_duration'][1]-partial['before'][0], 120)
        full = window.windows(T-25, T, T+3*window.DAY)
        self.assertEqual(full['day2'], (T+window.DAY, T+2*window.DAY))
        self.assertEqual(full['before'], (T-25-window.DAY, T-25))
        with self.assertRaises(ValueError):
            window.windows(T+1, T, T+120)

    def test_scope_and_boundaries(self):
        bounds = window.windows(T-25, T, T+100)
        link = '/category/private/?pp=24&add-to-cart=67890'
        data = (hit(T-2*window.DAY) + hit(T-26, link, 503) + hit(T-25, link, 503) +
                hit(T-1, link, 503) + hit(T, link, 410) + hit(T+1, '/p/private/?add-to-cart=67890', 302) +
                hit(T+2, '/brand/private/?add-to-cart=123', 410, 'HEAD') +
                hit(T+3, '/?wc-ajax=add_to_cart', 200, 'POST') +
                hit(T+4, '/?wc-ajax=checkout', 503, 'POST') + hit(T+5, '/?add-to-cart=123') +
                hit(T+6, '/category/private/?per_page=20') + hit(T+100, link, 503))
        report = window.scan(io.BytesIO(data), bounds, len(data))
        pre, post = (report['totals'][k] for k in ('before', 'day1'))
        self.assertEqual(pre['requests'], 1)
        self.assertEqual(pre['category_503'], 1)
        self.assertEqual(post['requests'], 7)
        self.assertEqual(post['legacy'], 3)
        self.assertEqual(post['category_add_size'], 1)
        self.assertEqual(post['category_size'], 1)
        self.assertEqual(post['legacy_410'], 2)
        self.assertEqual(post['legacy_302'], 1)
        self.assertEqual(post['checkout_non2xx'], 1)
        self.assertEqual(post['503'], 1)
        self.assertEqual(post['add_to_cart'], 1)
        self.assertFalse(report['check_start'])
        for text in ['private', '192.0.2.1', '67890', 'wc-ajax']:
            self.assertNotIn(text, json.dumps(report))

    def test_error_clock_and_incomplete_scan(self):
        label = time.strftime('%a %b %d %H:%M:%S.123456 %Y', time.localtime(T))
        data = ('[%s] [proxy_fcgi:error] (110)Connection timed out: AH00957: message\n' % label).encode()
        out = window.scan(io.BytesIO(data), {'day1': (T, T + 30)}, len(data), True)
        self.assertEqual(out['totals']['day1'], {'AH00957': 1, 'AH00957_timeout': 1})
        self.assertEqual(out['check_start'], ['day1'])
        out = window.scan(io.BytesIO(hit(T)*2), {'day1': (T-300, T+60)}, 10)
        self.assertEqual(out['check_start'], ['day1'])
        self.assertFalse(out['totals']['day1'])

    def test_recent_fastcgi_context(self):
        access = (hit(T-1, status=503) + hit(T, '/category/private/?add-to-cart=67890', 410)
                  + hit(T+1, '/?wc-ajax=checkout&customer=private', 503, 'POST')
                  + hit(T+2, '/wp-admin/admin.php?page=lca-checkout-funnel', 504)
                  + hit(T+60, '/checkout/order-pay/67890/?key=private')
                  + hit(T+120, '/cart_lh_klassick/', 500) + hit(T+3600, status=503))
        errors = (error(T-1) + error(T) + error(T+1, 'AH01068: Got bogus version 42')
                  + error(T+2, '(110)Connection timed out: AH00957: private')
                  + error(T+2, 'AH01079: private') + error(T+60) + error(T+180)
                  + error(T+120, 'AH01071: PHP stderr AH01068: bogus')
                  + error(T+120, 'warning, referer: https://private.test/AH01068:')
                  + error(T+3600))
        data = run_report(['--last-hours', '1', '--fastcgi'], access, errors)
        self.assertEqual(data['utc']['recent'], [window.stamp(T), window.stamp(T+3600)])
        self.assertEqual(data['error']['totals']['recent']['AH01068'], 4)
        self.assertEqual(data['access']['totals']['recent']['5xx'], 3)
        report = data['fastcgi']['recent']
        self.assertEqual(sum(report['requests_by_route'].values()), data['access']['totals']['recent']['requests'])
        self.assertEqual(report['requests_by_route']['device_report'], 1)
        self.assertEqual(report['5xx_by_route'], {'cart': 1, 'checkout': 1, 'device_report': 1})
        self.assertEqual(report['AH01068_minutes'], {'minutes': 3, 'with_5xx': 1, 'with_timeout': 1,
                         'with_connection_errors': 1, 'without_access_records': 1})
        same = report['totals_in_AH01068_minutes']
        self.assertEqual((same['version_zero'], same['version_nonzero']), (3, 1))
        self.assertEqual((same['requests'], same['5xx'], same['503']), (4, 2, 1))
        self.assertEqual(same['requests_checkout_page'], 1)
        self.assertEqual(same['requests_legacy'], 1)
        peak = report['peak_minutes'][0]
        self.assertEqual(peak['utc'], window.stamp(T - T % 60))
        self.assertEqual((peak['AH01068'], peak['AH00957'], peak['AH01079']), (2, 1, 1))
        self.assertNotIn('requests_legacy', peak)
        for token in ['98765', '192.0.2.1', '12345', 'private', '67890', 'wc-ajax', 'order-pay']:
            self.assertNotIn(token, json.dumps(data))

    def test_same_minute_across_deployment_and_peak_limit(self):
        args = ['--start', window.stamp(T-5), '--end', window.stamp(T)]
        access = hit(T-6, status=503) + hit(T-1, status=503) + hit(T)
        errors = error(T-6) + error(T-2) + b''.join(error(T + 60*i) for i in range(5))
        data = run_report(args + ['--fastcgi'], access, errors)
        fastcgi = data.pop('fastcgi')
        self.assertEqual(data, run_report(args, access, errors))
        self.assertEqual(fastcgi['before']['AH01068_minutes']['with_5xx'], 1)
        self.assertEqual(fastcgi['day1']['AH01068_minutes']['with_5xx'], 0)
        self.assertEqual(fastcgi['day1']['AH01068_minutes']['minutes'], 5)
        self.assertEqual(len(fastcgi['day1']['peak_minutes']), 3)

    def test_api_files_and_dispatch_errors(self):
        access = (hit(T, '/xmlrpc.php?x=private', 503, 'POST') + hit(T+1, '/xmlrpc.php', 503)
                  + hit(T+2, '/wp-json/wc/private/67890', 500) + hit(T+3, '/?rest_route=/private')
                  + hit(T+4, '/wp-json') + hit(T+5, '/?s=private') + hit(T+6, '/')
                  + hit(T+7, '/wp-content/uploads/private.JPEG?x=67890')
                  + hit(T+8, '/wp-admin/private.css') + hit(T+9, '/wp-login.php')
                  + hit(T+10, '/private/?image=file.png') + hit(T+11, '/wp-json/private.jpg'))
        errors = (error(T) + error(T+1, '(22)Invalid argument: AH01075: Error dispatching request')
                  + error(T+70, '(110)Connection timed out: AH01075: Error dispatching request'))
        data = run_report(['--last-hours', '1', '--fastcgi'], access, errors)
        report = data['fastcgi']['recent']
        self.assertEqual(report['requests_by_route'], {'xmlrpc': 2, 'wp_json': 4, 'root': 2,
                         'static_file': 2, 'php_file': 1, 'other': 1})
        self.assertEqual(report['5xx_by_route'], {'xmlrpc': 2, 'wp_json': 1})
        self.assertEqual(report['503_by_route'], {'xmlrpc': 2})
        self.assertEqual(report['totals_in_AH01068_minutes']['AH01075_invalid_argument'], 1)
        self.assertEqual(report['AH01068_minutes']['with_timeout'], 0)
        totals = data['error']['totals']['recent']
        self.assertEqual((totals['AH01075'], totals['AH01075_timeout'], totals['AH01075_invalid_argument']),
                         (2, 1, 1))
        for token in ['wp-login.php', 'JPEG', 'private', '67890', 'file.png']:
            self.assertNotIn(token, json.dumps(data))

    def test_hour_bounds_and_modes(self):
        for args in [[], ['--last-hours', '0'], ['--last-hours', '49'], ['--start', window.stamp(T)],
                     ['--end', window.stamp(T), '--last-hours', '1']]:
            with contextlib.redirect_stderr(io.StringIO()), self.assertRaises(SystemExit) as exc:
                run_report(args, b'', b'')
            self.assertEqual(exc.exception.code, 2)


if __name__ == '__main__':
    unittest.main()
