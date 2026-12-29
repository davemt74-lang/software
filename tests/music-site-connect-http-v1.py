#!/usr/bin/env python3
"""Exercise VP3's real proof client over loopback TLS. Requires PHP cURL and openssl."""
import json
import os
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
import ssl
import subprocess
import tempfile
import threading
import time
import unittest


ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('VP3_PHP_BINARY', 'php')
HOST = 'artist.example.test'

# PHP's CLI-only shims supply deterministic DNS and change only the socket destination
# and trust store. libcurl still validates the original HTTPS hostname and certificate.
CLIENT = r"""
require 'includes/music-site-connect-v1.php';
$config = ['site'=>['base_url'=>'https://vp3.me']];
$host = $argv[3];
function dns_get_record($name, $type) {
    global $host, $argv;
    if ($name !== $host) exit(10);
    if ($argv[4] === 'mixed') return [['ip'=>'1.1.1.1'], ['ip'=>'127.0.0.1']];
    return [['ipv6'=>'2606:4700:4700::1111'], ['ip'=>'1.1.1.1'], ['ip'=>'1.1.1.1'], ['ip'=>'1.0.0.1']];
}
function curl_setopt_array($ch, $options) {
    global $argv, $host;
    $pin = $host.':443:1.1.1.1';
    if (curl_version()['version_number'] >= 0x073b00) $pin .= ',1.0.0.1';
    if ($options[CURLOPT_RESOLVE] !== [$pin]
        || $options[CURLOPT_FOLLOWLOCATION] || $options[CURLOPT_PROTOCOLS] !== CURLPROTO_HTTPS
        || !$options[CURLOPT_SSL_VERIFYPEER] || $options[CURLOPT_SSL_VERIFYHOST] !== 2
        || $options[CURLOPT_PROXY] !== '' || $options[CURLOPT_NETRC] !== CURL_NETRC_IGNORED) exit(11);
    foreach ($options as $key=>$value) if (!curl_setopt($ch, $key, $value)) exit(12);
    return curl_setopt($ch, CURLOPT_CAINFO, $argv[2])
        && curl_setopt($ch, CURLOPT_CONNECT_TO, ['::127.0.0.1:'.$argv[1]]);
}
try {
    $result = music_site_connect_v1_proof(['origin'=>'https://'.$host, 'request_hash'=>str_repeat('b',64)], []);
    echo json_encode($result);
} catch (MusicProviderV1Exception $e) {
    echo json_encode(['http'=>$e->httpStatus, 'code'=>$e->publicCode, 'reason'=>$e->details['proof_reason']??null,
        'message'=>$e->getMessage(), 'details'=>$e->details]);
}
"""


class Artist(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def handle(self):
        try:
            super().handle()
        except ConnectionError:
            # The wrong-host test aborts TLS before sending a request.
            if not self.server.expect_abort:
                raise

    def do_GET(self):
        self.server.visits.append((self.path, self.headers))
        status, body, extra = self.server.reply
        is_json = isinstance(body, dict)
        payload = (json.dumps(body) if is_json else body).encode()
        self.send_response(status)
        self.send_header('Content-Type', 'application/json; charset=utf-8' if is_json else 'text/html')
        self.send_header('Content-Length', str(len(payload)))
        for name, value in extra.items():
            self.send_header(name, value)
        self.end_headers()
        self.wfile.write(payload)


class ProofTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        directory = tempfile.TemporaryDirectory(prefix='vp3-proof-')
        cls.addClassCleanup(directory.cleanup)
        cls.cert = Path(directory.name) / 'cert.pem'
        key = Path(directory.name) / 'key.pem'
        subprocess.run(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '1',
                        '-subj', '/CN=' + HOST, '-addext', 'subjectAltName=DNS:' + HOST,
                        '-keyout', key, '-out', cls.cert], check=True, stderr=subprocess.PIPE)
        tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        tls.load_cert_chain(cls.cert, key)
        cls.server = HTTPServer(('127.0.0.1', 0), Artist)
        cls.addClassCleanup(cls.server.server_close)
        cls.server.socket = tls.wrap_socket(cls.server.socket, server_side=True)
        threading.Thread(target=cls.server.serve_forever, daemon=True).start()
        cls.addClassCleanup(cls.server.shutdown)

    def setUp(self):
        self.proof = dict(ok=True, protocol='vp3_music_pair_v1', origin='https://' + HOST,
                          provider_url='https://vp3.me/api/music-provider-v1.php',
                          request_hash='b' * 64, credential_hash='a' * 64, expires_at=int(time.time()) + 500)

    def fetch(self, status, body, extra=None, host=HOST, dns='public'):
        self.server.visits = []
        self.server.expect_abort = host != HOST
        self.server.reply = status, body, extra or {}
        output = subprocess.check_output(
            [PHP, '-d', 'disable_functions=dns_get_record,curl_setopt_array', '-r', CLIENT,
             str(self.server.server_port), self.cert, host, dns], cwd=ROOT, timeout=15, text=True)
        self.assertNotIn('REMOTE_PRIVATE_TEXT', output)
        self.assertEqual(len(self.server.visits), 1 if host == HOST and dns == 'public' else 0)
        if self.server.visits:
            path, headers = self.server.visits[0]
            self.assertEqual(path, '/api/vp3-music-pair.php')
            self.assertEqual(headers['Host'], HOST)
            self.assertEqual(headers['User-Agent'], 'VP3-Connect/1.0')
            self.assertIn('no-cache', headers.get('Cache-Control', ''))
            self.assertEqual(headers['Accept'], 'application/json')
            for name in ('Authorization', 'Cookie', 'Proxy-Authorization', 'Referer', 'Content-Length'):
                self.assertNotIn(name, headers)
        return json.loads(output)

    def test_proof(self):
        self.assertEqual(self.fetch(200, self.proof),
                         dict(credential_hash='a' * 64, expires_at=self.proof['expires_at']))
        mismatch = self.fetch(200, dict(self.proof, request_hash='c' * 64))
        self.assertEqual((mismatch['http'], mismatch['code']), (422, 'verification_failed'))
        expired = self.fetch(200, dict(self.proof, expires_at=1))
        self.assertEqual((expired['http'], expired['code']), (410, 'expired'))

    def test_wrong_tls_hostname_and_mixed_dns(self):
        result = self.fetch(200, self.proof, host='wrong.example.test')
        self.assertEqual((result['code'], result['reason']), ('verification_unavailable', 'tls'))
        result = self.fetch(200, self.proof, dns='mixed')
        self.assertEqual((result['code'], result['reason']), ('verification_unavailable', 'dns'))

    def test_failure_reasons(self):
        html = '<html>REMOTE_PRIVATE_TEXT</html>'
        for status, body, extra, reason in [
            (403, html, {'CF-Mitigated': 'challenge', 'CF-Ray': '0123456789abcdef-PHX'}, 'challenge'),
            (200, self.proof, {'CF-Mitigated': 'challenge'}, 'challenge'),
            (403, html, {'CF-Ray': 'REMOTE_PRIVATE_TEXT'}, 'blocked'),
            (406, html, {}, 'blocked'),
            (404, {'ok': False}, {}, 'missing'),
            (301, html, {'Location': '/REMOTE_PRIVATE_TEXT'}, 'redirect'),
            (200, html, {}, 'response'),
            (408, html, {}, 'timeout'),
            (429, html, {}, 'busy'),
            (503, html, {}, 'busy'),
        ]:
            with self.subTest(status=status, reason=reason):
                result = self.fetch(status, body, extra)
                self.assertEqual((result['http'], result['code'], result['reason']),
                                 (502, 'verification_unavailable', reason))
                check = result['details']['check']
                self.assertIn(f'GET https://{HOST}/api/vp3-music-pair.php', check)
                self.assertIn(f'HTTP {status}', check)
                if status == 403 and reason == 'challenge':
                    self.assertIn('0123456789abcdef-PHX', check)


if __name__ == '__main__':
    unittest.main()
