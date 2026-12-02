"""Verify guest checkout on a disposable OpenCart 4 shop with a digital test product."""

import argparse
import re
from urllib.parse import urljoin
from uuid import uuid4

import requests


def guest_checkout(shop_url, product_id):
    endpoint = urljoin(shop_url.rstrip('/') + '/', 'index.php')
    session = requests.Session()

    def request(route, data=None):
        response = session.request(
            'GET' if data is None else 'POST',
            endpoint,
            params={'route': route, 'language': 'en-gb'},
            data=data,
            timeout=30,
        )
        response.raise_for_status()
        return response

    def json_response(route, data=None):
        result = request(route, data).json()
        if result.get('error') or result.get('redirect'):
            raise RuntimeError(f'{route}: {result.get("error") or "unexpected redirect"}')
        return result

    # Start with a new session and the same sequence of requests made by the stock checkout.
    request('common/home')
    json_response('checkout/cart.add', {'product_id': product_id, 'quantity': 1})
    request('checkout/checkout')
    profile = {
        'account': 0, 'customer_group_id': 1, 'firstname': 'QA', 'lastname': 'Buyer',
        'email': f'tbank-{uuid4().hex}@example.invalid', 'telephone': '1111111111',
        'agree': 1, 'shipping_address': 1,
    }
    for kind in ('payment', 'shipping'):
        for field, value in {'address_1': '1 Example Street', 'city': 'London', 'postcode': 'SW1A 1AA', 'country_id': 222, 'zone_id': 3563}.items():
            profile[kind + '_' + field] = value
    json_response('checkout/register.save', profile)
    methods = json_response('checkout/payment_method.getMethods')['payment_methods']
    option = methods.get('tbank', {}).get('option', {}).get('tbank', {})
    if option.get('code') != 'tbank.tbank':
        raise RuntimeError('T-Bank was not offered as a native payment option')
    json_response('checkout/payment_method.save', {'payment_method': option['code']})
    request('checkout/payment_method.agree', {'agree': 1})
    page = request('checkout/confirm.confirm')
    token = re.search(r"CHECKOUT_CSRF\s*=\s*'([^']+)'", page.text)
    if not token:
        raise RuntimeError('The native checkout did not render the T-Bank confirmation form')
    return session, token.group(1)


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('shop', help='Disposable storefront URL')
    parser.add_argument('product', type=int, help='ID of a digital test product available for guest checkout')
    args = parser.parse_args()
    guest_checkout(args.shop, args.product)
    print('PASS native cart, guest checkout, payment method and confirmation form')
