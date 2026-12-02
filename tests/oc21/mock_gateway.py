"""TLS fixture for tests/oc21/stand.py. Run with the certificate and key as arguments."""
import hashlib
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import ssl
import sys


def signature(payload, password='fixture-secret'):
    fields = {
        key: str(value).lower() if isinstance(value, bool) else str(value)
        for key, value in payload.items()
        if key != 'Token' and not isinstance(value, (dict, list))
    }
    fields['Password'] = password
    return hashlib.sha256(''.join(fields[key] for key in sorted(fields)).encode()).hexdigest()


class Bank(BaseHTTPRequestHandler):
    def reply(self, **fields):
        raw = json.dumps({'Success': True, 'ErrorCode': '0', **fields}).encode()
        self.send_response(200)
        self.send_header('Content-type', 'application/json')
        self.send_header('Content-length', str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def do_POST(self):
        data = json.loads(self.rfile.read(int(self.headers['content-length'])))
        if data.get('TerminalKey') != 'fixture-terminal' or data.get('Token') != signature(data):
            self.send_error(403)
            return
        if self.path == '/v2/Init':
            order = int(data['OrderId'].split('_')[0])
            self.reply(PaymentId=str(10000000 + order), Status='NEW', Amount=data['Amount'],
                       OrderId=data['OrderId'], PaymentURL='https://checkout.example.test/payment')
        elif self.path == '/v2/GetQr':
            value = ('<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h1v1z"/></svg>'
                     if data['DataType'] == 'IMAGE' else 'https://checkout.example.test/sbp')
            self.reply(Data=value)
        else:
            self.send_error(404)

    def do_GET(self):
        if self.path.endswith('/status'):
            self.reply(Params={'Allowed': True, 'Version': '2.0'})
        elif self.path.endswith('/link'):
            self.reply(Params={'RedirectUrl': 'https://checkout.example.test/tpay'})
        else:
            self.send_error(404)


if __name__ == '__main__':
    server = ThreadingHTTPServer(('0.0.0.0', 443), Bank)
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.load_cert_chain(sys.argv[1], sys.argv[2])
    server.socket = context.wrap_socket(server.socket, server_side=True)
    server.serve_forever()
