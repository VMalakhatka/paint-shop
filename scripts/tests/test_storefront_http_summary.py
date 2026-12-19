"""Synthetic tests. No raw fields or attacker-controlled labels in the output."""
import datetime
import io
import json
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import storefront_http_summary as http_summary

END = datetime.date(2026, 12, 11)


def request(day, target, status=200, method='GET'):
    return ('192.0.2.1 - - [%02d/Dec/2026:08:15:22 +0100] "%s %s HTTP/1.1" %d 85\n'
            % (day, method, target, status)).encode()


class SummaryTest(unittest.TestCase):
    def test_summary(self):
        data = (request(9, '/checkout/', 500) + request(10, '/cart_lh_klassick/') +
                request(10, '/checkout/order-pay/12345/?key=secret') +
                request(10, '/checkout/order-received/12345/?key=secret') +
                request(10, '/?s=email%40example.com') +
                request(10, '/category/private/?brand=secret') +
                request(11, '/p/private/', 404) + request(11, '/category/private/', 503) +
                request(11, '/?foo=1&wc-ajax=checkout', 200, 'POST') +
                request(11, '/?wc-ajax=update_order_review', 429, 'POST') +
                request(11, '/?wc-ajax=checkout', 200) +
                request(11, '/wp-admin/?s=secret') + b'invalid\n' + request(12, '/p/private/'))
        out = http_summary.summarize(io.BytesIO(data), END, 2, 10240)
        self.assertFalse(out['check_coverage'])
        self.assertEqual(out['unparsed_in_scan'], 1)
        routes = out['routes']
        self.assertEqual(set(routes), {'cart','payment_page','receipt_page','search','filter',
                                       'product','category','submit','recalculate'})
        self.assertEqual(routes['submit']['requests'], 1)
        self.assertEqual(routes['category']['5xx'], 1)
        self.assertEqual(routes['product']['404'], 1)
        self.assertEqual(routes['recalculate']['429'], 1)
        for token in ['192.0.2.1', '12345', 'secret', 'email', 'private', '08:15', 'example.com']:
            self.assertNotIn(token, json.dumps(out))

    def test_catalog_404_counts_requests_without_paths(self):
        data = (request(10, '/p/outside/', 404) + request(11, '/p/secret/', 404) * 2 +
                request(11, '/p/secret/feed', 404) + request(11, '/category/private/', 404) +
                request(11, '/category/private/page/124/?brand=secret', 404) +
                request(11, '/product_cat-sitemap19.xml', 404) +
                request(11, '/sitemap_index.xml') + request(11, '/other.xml', 404) +
                request(11, '/p/secret/', 404, 'POST') + request(12, '/sitemap.xml', 404))
        out = http_summary.summarize(io.BytesIO(data), END, 1, 10240)
        self.assertEqual(out['catalog_404'], {'product': 2, 'product_nested': 1,
                         'category': 1, 'category_pagination': 1, 'sitemap': 1})
        self.assertEqual(out['routes']['sitemap']['requests'], 2)
        self.assertEqual(out['routes']['filter']['404'], 1)
        for token in ['secret', 'private', '124', 'sitemap19', 'outside']:
            self.assertNotIn(token, json.dumps(out))

    def test_category_variants_are_separate_from_actual_post_actions(self):
        data = (request(11, '/category/private/?add-to-cart=987654', 410) +
                request(11, '/category/private/?pp=24&add-to-cart=987654', 302) +
                request(11, '/category/private/?add-to-cart=987654&pp=12', 410, 'HEAD') +
                request(11, '/category/private/?per_page=20&brand=secret', 503) +
                request(11, '/category/private/?test=add-to-cart&notpp=20') +
                request(11, '/category/private/?pp=24', 302, 'POST') +
                request(11, '/p/private/?add-to-cart=987654', 410) +
                request(11, '/brand/private/?add-to-cart=987654', 410) +
                request(11, '/?wc-ajax=add_to_cart', 200, 'POST'))
        out = http_summary.summarize(io.BytesIO(data), END, 1, 10240)
        variants = out['catalog_variants']
        self.assertEqual(variants['add']['410'], 1)
        self.assertEqual(variants['add_size'], {'requests': 2, '3xx': 1, '302': 1, '4xx': 1, '410': 1})
        self.assertEqual(variants['size']['503'], 1)
        self.assertEqual(variants['product_add']['410'], 1)
        self.assertEqual(variants['brand_add']['410'], 1)
        self.assertEqual(variants['other']['requests'], 1)
        self.assertEqual(out['routes']['add']['requests'], 1)
        for token in ('private', 'secret', '987654'):
            self.assertNotIn(token, json.dumps(out))

    def test_partial_tail_and_empty(self):
        data = b''.join(request(i, '/checkout/') for i in [9,10,11,12])
        for stream in [io.BytesIO(data), io.BytesIO(b'')]:
            out = http_summary.summarize(stream, END, 2, 100)
            self.assertTrue(out['check_coverage'])
            self.assertLessEqual(out['scan_bytes'], 100)

    def test_oversize_and_partial_lines(self):
        data = b'Z' * 65536 + request(11, '/cart_lh_klassick/') + request(11, '/checkout/')[:-1]
        out = http_summary.summarize(io.BytesIO(data), END, 1, len(data))
        self.assertEqual(out['routes'], {})
        self.assertEqual(out['unparsed_in_scan'], 2)


if __name__ == '__main__':
    unittest.main()
