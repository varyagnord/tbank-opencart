"""Install a native T-Bank ZIP on a disposable OpenCart 4.0.0.x or 4.0.1.x."""

import argparse
import html
import os
from pathlib import Path
from urllib.parse import parse_qs, urljoin, urlsplit

from bs4 import BeautifulSoup
import requests


def install(base, package, username, password, first_release=False):
    admin = base.rstrip('/') + '/admin/index.php'
    client = requests.Session()
    login = client.get(admin, params={'route': 'common/login'}, timeout=30)
    action = BeautifulSoup(login.content, 'html.parser').select_one('form[action]')['action']
    login = client.post(action, data={'username': username, 'password': password}, timeout=30)
    token = parse_qs(urlsplit(html.unescape(login.json()['redirect'])).query)['user_token'][0]

    def request(route, **kw):
        params = dict(route=route, user_token=token, **kw.pop('params', {}))
        response = client.request(kw.pop('method', 'GET'), admin, params=params, timeout=60, **kw)
        response.raise_for_status()
        return response

    def checked(response):
        data = response.json()
        assert not data.get('error'), data['error']
        return data

    with package.open('rb') as stream:
        checked(request('marketplace/installer|upload', method='POST', files={'file': ('tbank.ocmod.zip', stream, 'application/zip')}))
    listing = request('marketplace/installer|extension' if first_release else 'marketplace/installer|list')
    row = next(r for r in BeautifulSoup(listing.content, 'html.parser').select('tr') if 'Т-Банк Эквайринг' in r.get_text())
    url = next(a['href'] for a in row.select('a[href]') if 'installer|install' in a['href'])
    for _ in range(50):
        step = checked(client.get(urljoin(admin, html.unescape(url)), timeout=60))
        url = step.get('next')
        if not url:
            break
    else:
        raise AssertionError('The native installer did not finish')
    checked(request('extension/payment|install', params={'extension': 'tbank', 'code': 'tbank'}))
    page = BeautifulSoup(request('extension/tbank/payment/tbank').content, 'html.parser')
    assert page.select_one('#form-payment-tbank') and len(page.select('.tbank-admin-nav a')) >= 7
    assert 'extension/tbank/payment/tbank|webhook' in str(page)
    return request


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('base')
    parser.add_argument('package', type=Path)
    parser.add_argument('--first-release', action='store_true')
    args = parser.parse_args()
    install(args.base, args.package, os.environ['OC4_TEST_USER'], os.environ['OC4_TEST_PASSWORD'], args.first_release)
    print('PASS native archive, payment registration, settings and webhook URL')
