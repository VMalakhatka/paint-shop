"""Synthetic fixtures only. No raw fields or line contents in the report."""
import calendar
import io
import json
import sys
import time
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import storefront_window as window

T = calendar.timegm((2026, 12, 19, 10, 4, 18))


def hit(t, path='/category/private/', status=200, method='GET'):
    stamp = time.strftime('%d/%b/%Y:%H:%M:%S', time.gmtime(t + 3600))
    return ('192.0.2.1 - - [%s +0100] "%s %s HTTP/1.1" %d 123\n' %
            (stamp, method, path, status)).encode()


class WindowTest(unittest.TestCase):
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


if __name__ == '__main__':
    unittest.main()
