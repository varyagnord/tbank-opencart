"""Run native installer and payment checks on a disposable clone of the project's ocStore 2.1 QA stand.

The clone uses the initial demo catalog (product 28), the ocStore QA FTP configuration,
a loopback web port, and its own MariaDB and mail sink. In its Docker network give
mock_gateway.py the DNS alias rest-api-test.tinkoff.ru and place the fixture certificate
at system/storage/qa-tbank.crt. Set TBANK_QA_ADMIN_PASSWORD and run
python tests/oc21/stand.py path/to/oc21.ocmod.zip (requests and beautifulsoup4 required).
"""
import argparse
from pathlib import Path
import os
import re
import subprocess
from urllib.parse import parse_qs, urlparse
import uuid

from bs4 import BeautifulSoup
import requests

from mock_gateway import signature


def sql(query):
    cmd = ['docker', 'exec', '-i', os.getenv('TBANK_QA_DB_CONTAINER', 'tbank-oc21-qa-db-1'),
           'sh', '-c', 'exec mysql --default-character-set=utf8 -N -uroot -p"$MARIADB_ROOT_PASSWORD" ocstore']
    return subprocess.run(cmd, input=query, capture_output=True, text=True, check=True).stdout.strip()


def check_page(response):
    response.raise_for_status()
    assert not re.search(r'(?:Fatal error:|xdebug-error xe-|<b>(?:Warning|Notice)</b>)', response.text), response.text[:800]
    return response


class Stand:
    def __init__(self):
        self.home = 'http://127.0.0.1:' + str(int(os.getenv('TBANK_QA_PORT', '18421')))
        self.admin_url = self.home + '/admin/index.php'
        self.previous_buyer = None
        self.admin_session = requests.Session()
        login = self.admin_session.post(self.admin_url, params={'route': 'common/login'}, timeout=30,
                                        data={'username': 'admin', 'password': os.environ['TBANK_QA_ADMIN_PASSWORD']},
                                        allow_redirects=False)
        self.token = parse_qs(urlparse(login.headers['Location']).query)['token'][0]

    def admin(self, route, post=None, **query):
        response = self.admin_session.request('POST' if post is not None else 'GET', self.admin_url,
                                              params={'route': route, 'token': self.token, **query}, data=post, timeout=45)
        return check_page(response)

    def upload(self, path):
        with path.open('rb') as archive:
            reply = self.admin_session.post(self.admin_url, params={'route': 'extension/installer/upload', 'token': self.token},
                                            files={'file': (path.name, archive)}, timeout=90)
        result = check_page(reply).json()
        assert 'step' in result, result
        for step in result['step']:
            reply = self.admin_session.post(step['url'].replace('&amp;', '&'), data={'path': step['path']}, timeout=90)
            details = check_page(reply).json() or {}
            assert 'error' not in details, details
        print('Native ZIP installer completed', len(result['step']), 'steps')

    def configure(self, flow='immediate'):
        values = {
            'status': 1, 'environment': 'test', 'terminal_key': 'fixture-terminal', 'secret_key': 'fixture-secret',
            'ssl_mode': 'custom_pem', 'custom_pem_path': '/var/www/html/system/storage/qa-tbank.crt',
            'enable_card': 1, 'enable_sbp_qr': 1, 'enable_tpay': 1, 'enable_saved_cards': 1, 'repeat_pay': 1,
            'bank_currency': 'store', 'pay_type': 'O', 'order_status_new': 1, 'order_status_confirmed': 5,
            'auto_email_pay_link': 1, 'logging_enabled': 1, 'flow_mode': flow, 'allowed_pay_statuses[]': 1,
            'title': 'T-Bank QA',
        }
        post = {'tbank_' + key: value for key, value in values.items()}
        page = self.admin('payment/tbank', dict(post, apply=1))
        assert page.history, 'Applying valid settings should redirect'
        doc = BeautifulSoup(page.content, 'html.parser')
        assert len(doc.select('.tbank-admin-nav [data-toggle="tab"]')) == 7
        assert doc.select_one('input[name=tbank_terminal_key]')['value'] == 'fixture-terminal'
        assert 'fixture-secret' not in doc.select_one('input[name=tbank_secret_key]').get('value', '')
        assert sql("SELECT COUNT(*) FROM oc_event WHERE code LIKE 'tbank%';") == '5'

    def checkout(self, channel, host=None):
        initial_stock = int(sql('SELECT quantity FROM oc_product WHERE product_id=28;'))
        buyer = requests.Session()
        if host is not None:
            buyer.headers['Host'] = host

        def catalog(route, form=None, **query):
            res = buyer.request('GET' if form is None else 'POST', self.home + '/index.php',
                                params={'route': route, **query}, data=form, timeout=30)
            return check_page(res)

        assert catalog('checkout/cart/add', {'product_id': 28, 'quantity': 1}).json()['success']
        email = uuid.uuid4().hex + '@example.test'
        address = dict(firstname='Test', lastname='Buyer', email=email, telephone='1234567', fax='', company='',
                       address_1='Test street 15', address_2='', city='Boston', postcode='02110', country_id=223,
                       zone_id=3635, agree=1, shipping_address=1, password='test-456', confirm='test-456', newsletter=0)
        assert not catalog('checkout/register/save', address).json()
        delivery = BeautifulSoup(catalog('checkout/shipping_method').content, 'html.parser').select_one('[name=shipping_method]')
        assert not catalog('checkout/shipping_method/save', dict(shipping_method=delivery['value'], comment='')).json()
        assert 'value="tbank"' in catalog('checkout/payment_method').text
        assert not catalog('checkout/payment_method/save', dict(payment_method='tbank', agree=1, comment='')).json()
        confirm = catalog('checkout/confirm')
        csrf = re.search(r"CHECKOUT_CSRF\s*=\s*'([a-f0-9]+)'", confirm.text).group(1)
        if channel == 'deferred':
            assert BeautifulSoup(confirm.content, 'html.parser').select_one('#button-tbank-deferred')
            accepted = catalog('payment/tbank/confirmDeferred', dict(csrf_token=csrf, reason='deferred')).json()
            assert accepted['success'] and 'checkout/success' in accepted['redirect'], accepted
            order = int(sql(f"SELECT order_id FROM oc_order WHERE email='{email}';"))
            assert sql(f'SELECT COUNT(*) FROM oc_tbank_transaction WHERE order_id={order};') == '0'
            assert 'tbank-repay-banner' in catalog('account/order/info', order_id=order).text
            print('Deferred checkout recorded the order and offered repayment')
            return
        result = catalog('payment/tbank/pay', dict(csrf_token=csrf, channel=channel)).json()
        assert result.get('success') and result.get('channel') == channel, result
        if channel == 'sbp_qr':
            assert result['qr_payload'].endswith('/sbp') and result['qr_img_src'].startswith('data:image/svg+xml;base64,')
        if channel == 'tpay':
            assert result['payment_url'].endswith('/tpay')
        payment_id = int(result['payment_id'])
        oid, bank_id, amount = sql(f"SELECT order_id,tbank_order_id,amount FROM oc_tbank_transaction WHERE payment_id={payment_id};").split('\t')
        order_id = int(oid)
        assert sql(f"SELECT COUNT(*) FROM oc_order_history WHERE order_id={order_id} AND comment LIKE '%{email}%';") == '1', 'Expected the post.order.history.add handler to send one payment link'
        pending = catalog('account/order/info', order_id=order_id)
        assert pending.text.count('class="alert alert-info tbank-repay-banner"') == 1
        banner = BeautifulSoup(pending.content, 'html.parser').select_one('.tbank-repay-banner a')
        signed = parse_qs(urlparse(banner['href']).query)
        assert 'repay-head-sum' in catalog('payment/tbank/repay', order_id=order_id, sig=signed['sig'][0]).text
        if self.previous_buyer is not None:
            foreign = self.previous_buyer.get(self.home + '/index.php', params={'route': 'account/order/info', 'order_id': order_id}, timeout=30)
            assert 'tbank-repay-banner' not in check_page(foreign).text
        self.previous_buyer = buyer
        assert 'tbank-account-cards-item' in catalog('account/account').text
        assert 'payment/tbank' in catalog('payment/tbank/cards').text
        assert self.admin('sale/order/info', order_id=order_id).text.count('id="tab-tbank"') == 1
        return payment_id, order_id, bank_id, int(amount), initial_stock

    def webhook(self, payment_id, order_id, bank_id, amount, initial_stock):
        url = self.home + '/index.php?route=payment/tbank/webhook'
        payload = dict(TerminalKey='fixture-terminal', PaymentId=str(payment_id), OrderId=bank_id, Amount=amount,
                       Status='CONFIRMED', Success=True, ErrorCode='0')
        assert requests.post(url, json=dict(payload, Token='bad'), timeout=30).status_code == 403
        for attempt in range(2):
            reply = requests.post(url, json=dict(payload, Token=signature(payload)), timeout=30)
            assert reply.status_code == 200 and reply.text == 'OK', reply.text
            state = sql(f"SELECT status,confirmed_amount,reconcile_required FROM oc_tbank_transaction WHERE payment_id={payment_id};")
            assert state == f'CONFIRMED\t{amount}\t0', state
            assert sql(f'SELECT order_status_id FROM oc_order WHERE order_id={order_id};') == '5'
            assert int(sql('SELECT quantity FROM oc_product WHERE product_id=28;')) == initial_stock - 1
            count = sql(f'SELECT COUNT(*) FROM oc_order_history WHERE order_id={order_id};')
            if attempt == 0:
                first_count = count
            else:
                assert count == first_count
        print('Payment', payment_id, 'confirmed, duplicate callback preserved stock and history')


if __name__ == '__main__':
    args = argparse.ArgumentParser(description=__doc__)
    args.add_argument('archive', type=Path)
    stand = Stand()
    stand.upload(args.parse_args().archive)
    if sql("SELECT COUNT(*) FROM oc_extension WHERE code='tbank' AND type='payment';") != '0':
        stand.admin('extension/payment/uninstall', extension='tbank')
        assert sql("SELECT COUNT(*) FROM oc_layout_module WHERE code='tbank';") == '0'
        assert sql("SELECT COUNT(*) FROM oc_event WHERE code LIKE 'tbank%';") == '0'
    stand.admin('extension/payment/install', extension='tbank')
    stand.configure()
    for channel in ('card', 'sbp_qr', 'tpay'):
        stand.webhook(*stand.checkout(channel))
    stand.configure(flow='deferred')
    stand.checkout('deferred')
