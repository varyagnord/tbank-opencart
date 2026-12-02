"""Exercise the native guest checkout on a disposable pre-4.0.2 shop with one digital product."""

import argparse
import json
import re
from uuid import uuid4

import requests


def guest_checkout(base, product):
    session = requests.Session()
    endpoint = base.rstrip('/') + '/index.php'

    def request(route, data=None):
        response = session.request('GET' if data is None else 'POST', endpoint,
                                   params={'route': route, 'language': 'en-gb'}, data=data, timeout=30)
        response.raise_for_status()
        return response

    def json_reply(route, data=None):
        reply = request(route, data).json()
        assert 'error' not in reply and 'redirect' not in reply, (route, reply)
        return reply

    request('common/home')
    json_reply('checkout/cart|add', {'product_id': product, 'quantity': 1})
    request('checkout/checkout')
    profile = {'account': 0, 'customer_group_id': 1, 'firstname': 'QA', 'lastname': 'Buyer',
               'email': f'qa-{uuid4().hex}@example.invalid', 'telephone': '1111111111',
               'agree': 1, 'shipping_address': 1}
    address = {'address_1': '1 Example Street', 'city': 'London', 'postcode': 'SW1A 1AA',
               'country_id': 222, 'zone_id': 3563}
    for kind in ('payment', 'shipping'):
        profile.update({f'{kind}_{field}': value for field, value in address.items()})
    json_reply('checkout/register|save', profile)
    methods = json_reply('checkout/payment_method|getMethods')['payment_methods']
    assert methods['tbank']['code'] == 'tbank' and methods['tbank']['title']
    json_reply('checkout/payment_method|save', {'payment_method': 'tbank'})
    request('checkout/payment_method|agree', {'agree': 1})
    confirm = request('checkout/confirm|confirm')
    action_urls = [json.loads('"' + url + '"') for url in re.findall(r"decodeOcUrl\('([^']+)'\)", confirm.text)]
    assert any('extension/tbank/payment/tbank|pay' in url for url in action_urls)
    csrf = re.search(r"CHECKOUT_CSRF\s*=\s*'([^']+)'", confirm.text)
    assert csrf, 'The T-Bank form must render inside the native confirmation page'
    return session, csrf[1]


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('base')
    parser.add_argument('product', type=int)
    args = parser.parse_args()
    guest_checkout(args.base, args.product)
    print('PASS native cart, guest, flat payment methods, confirmation form')
