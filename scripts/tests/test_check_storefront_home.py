"""Offline responses for the public home check. No real DNS, requests, or credentials."""
import gzip
import http.client
import io
import json
from pathlib import Path
import sys
import unittest
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
import check_storefront_home as home


CONFIG = {'id': 'G-EXAMPLE7', 'nonce': 'private_nonce', 'events': [],
          'url': 'https://kreul.com.ua/wp-admin/admin-ajax.php'}
INLINE = '<script>/* <![CDATA[ */\nwindow.lavkaAnalyticsConfig = %s;\n/* ]]> */</script>' % json.dumps(CONFIG)
EXTERNAL = '<script src="%s?ver=0.14.1"></script>' % home.SCRIPT
PREFIX = '<!doctype html><html><body><main>Вітрина</main>'
FOOTER = '<footer>Контакти</footer>'
SUFFIX = '</body></html><!-- cache -->'
PAGE = PREFIX + FOOTER + INLINE + EXTERNAL + SUFFIX


def reply(data=PAGE, status=200, content_type='text/html; charset=UTF-8', headers=''):
    """Feed the standard library's HTTP parser an in-memory wire response."""
    if isinstance(data, str):
        data = data.encode('utf-8')
    head = 'HTTP/1.1 %d Test\r\nContent-Type: %s\r\n%s\r\n' % (status, content_type, headers)
    sock = mock.Mock()
    sock.makefile.return_value = io.BytesIO(head.encode('ascii') + data)
    response = http.client.HTTPResponse(sock)
    response.begin()
    return response


class HomepageTest(unittest.TestCase):
    def setUp(self):
        patch = mock.patch.object(http.client, 'HTTPSConnection')
        self.https = patch.start()
        self.addCleanup(patch.stop)
        self.conn = self.https.return_value

    def check(self, response, expected=None, code=0, failure=None):
        self.https.reset_mock()
        self.conn.getresponse.return_value = response
        status, result = home.probe(expected)
        self.https.assert_called_once_with('kreul.com.ua', timeout=8)
        self.conn.request.assert_called_once_with('GET', '/', headers={
            'User-Agent': 'Lavka-Homepage-Check/1', 'Accept-Encoding': 'gzip', 'Connection': 'close'})
        self.conn.close.assert_called_once_with()
        self.assertEqual(status, code, result)
        self.assertEqual(result['ok'], code == 0)
        if failure:
            self.assertIn(failure, result['failures'])
        self.assertNotIn('private', json.dumps(result))
        self.assertNotIn('G-EXAMPLE7', json.dumps(result))
        return result

    def test_complete_html(self):
        size = len(PAGE.encode())
        result = self.check(reply(headers='Content-Length: %d\r\n' % size), '0.14.1')
        self.assertEqual(result['http'], 200)
        self.assertEqual(result['html_bytes'], size)
        self.assertEqual(result['response_bytes'], size)
        self.assertTrue(all(result['checks'].values()))
        self.assertEqual(result['version'], '0.14.1')
        self.assertLessEqual(result['headers_ms'], result['elapsed_ms'])

    def test_compact_utf8_config_and_identical_size_incomplete_page(self):
        cfg = dict(CONFIG, labels={'message': 'Вимірювання аналітики й пошук товарів'})
        raw = PAGE.replace(json.dumps(CONFIG), json.dumps(cfg, ensure_ascii=False)).encode()
        for size in (114680, 122872, 125000):
            with self.subTest(size=size):
                complete = raw.replace(b'</main>', b' ' * (size - len(raw)) + b'</main>')
                result = self.check(reply(complete), '0.14.1')
                self.assertEqual(result['html_bytes'], size)
                cut = complete.split(b'</body>')[0].ljust(size)
                self.check(reply(cut), '0.14.1', code=1, failure='body_end')

    def test_complete_gzip_with_absolute_script(self):
        html = PAGE.replace('src="/', 'src="https://kreul.com.ua/').encode()
        raw = gzip.compress(html)
        result = self.check(reply(raw, headers='Content-Encoding: gzip\r\nContent-Length: %d\r\n' % len(raw)))
        self.assertEqual(result['html_bytes'], len(html))
        self.assertEqual(result['response_bytes'], len(raw))

    def test_http_200_with_missing_tail_even_if_content_length_matches(self):
        for marker, missing in [('<footer', 'footer'), (EXTERNAL, 'script'),
                                ('</body>', 'body_end'), ('</html>', 'html_end')]:
            partial = PAGE[:PAGE.index(marker)].encode('utf-8')
            with self.subTest(marker=marker):
                result = self.check(reply(partial, headers='Content-Length: %d\r\n' % len(partial)),
                                    code=1, failure=missing)
                self.assertEqual(result['http'], 200)

    def test_ignore_inert_markup_and_wrong_script(self):
        for container in ['<!--%s-->', '<template>%s</template>', '<noscript>%s</noscript>',
                          '<textarea>%s</textarea>', '<iframe>%s</iframe>']:
            with self.subTest(container=container):
                result = self.check(reply(PREFIX + container % (FOOTER + INLINE + EXTERNAL) + SUFFIX),
                                    code=1, failure='script')
                self.assertFalse(result['checks']['footer'])
        for replacement in ['https://other.invalid/', 'http://kreul.com.ua/']:
            self.check(reply(PAGE.replace('src="/', 'src="' + replacement)), code=1, failure='script')
        self.check(reply(PAGE.replace('storefront.js?', 'storefront.js.map?')), code=1, failure='script')
        self.check(reply(PAGE.replace('<script src=', '<script type="application/json" src=')),
                   code=1, failure='script')
        self.check(reply(PAGE.replace(EXTERNAL, EXTERNAL * 2)), code=1, failure='single_script')

    def test_configuration_must_be_valid_before_script(self):
        self.check(reply(PREFIX + FOOTER + EXTERNAL + INLINE + SUFFIX), code=1, failure='config')
        self.check(reply(PAGE.replace(json.dumps(CONFIG), '{broken')), code=1, failure='config')
        for change in [{'id': 'no'}, {'events': {}}, {'nonce': ''}, {'url': 42},
                       {'url': 'https://other.invalid/wp-admin/admin-ajax.php'}]:
            with self.subTest(change=change):
                page = PAGE.replace(json.dumps(CONFIG), json.dumps(dict(CONFIG, **change)))
                self.check(reply(page), code=1, failure='config')

    def test_versions(self):
        self.check(reply(), '0.13.0', code=1, failure='version')
        for version in ['private_version', '0.14.1&amp;ver=0.13.0']:
            result = self.check(reply(PAGE.replace('0.14.1', version)), '0.14.1', 1, 'version')
            self.assertIsNone(result['version'])

    def test_transport_boundaries(self):
        for status in (301, 403, 503):
            self.check(reply(status=status, headers='Location: https://private.invalid/\r\n'),
                       code=1, failure='http_status')
        self.check(reply(content_type='application/json'), code=1, failure='content_type')
        self.check(reply(headers='Content-Encoding: br\r\n'), code=1, failure='encoding')
        self.check(reply(headers='Content-Length: 90000\r\n'), code=1, failure='content_length')
        self.check(reply(b'9\r\nabc', headers='Transfer-Encoding: chunked\r\n'), code=1, failure='incomplete_read')
        self.check(reply(gzip.compress(PAGE.encode())[:-2], headers='Content-Encoding: gzip\r\n'),
                   code=1, failure='invalid_gzip')
        self.check(reply(b'private', headers='Content-Encoding: gzip\r\n'), code=1, failure='invalid_response')

    def test_bounded_input_and_decompression(self):
        large = b'a' * (home.LIMIT + 10)
        result = self.check(reply(large), code=1, failure='response_limit')
        self.assertEqual(result['response_bytes'], home.LIMIT + 1)
        self.check(reply(gzip.compress(large), headers='Content-Encoding: gzip\r\n'),
                   code=1, failure='html_limit')

    def test_connection_errors_do_not_leak_details(self):
        for exc, category in [(TimeoutError, 'timeout'), (OSError, 'connection'),
                              (http.client.HTTPException, 'connection')]:
            self.conn.getresponse.side_effect = exc('private transport detail')
            self.check(None, code=2, failure=category)


if __name__ == '__main__':
    unittest.main()
