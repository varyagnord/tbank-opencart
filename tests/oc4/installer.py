"""Install the native ZIP using an isolated OpenCart 4 admin. Needs requests and beautifulsoup4."""

import argparse
import os
from pathlib import Path
from urllib.parse import parse_qs, urljoin, urlsplit

import requests
from bs4 import BeautifulSoup


def install(admin, archive, username, password):
    session = requests.Session()
    endpoint = urljoin(admin.rstrip('/') + '/', 'index.php')
    login = session.get(endpoint, params={'route': 'common/login'}, timeout=20)
    login.raise_for_status()
    form = BeautifulSoup(login.text, 'html.parser').select_one('form[action]')
    reply = session.post(urljoin(login.url, form['action']), data={'username': username, 'password': password}, timeout=20).json()
    token = parse_qs(urlsplit(reply['redirect']).query)['user_token'][0]

    def route(action, **kwargs):
        params = kwargs.pop('params', {})
        response = session.request(kwargs.pop('method', 'GET'), endpoint, params={**params, 'route': action, 'user_token': token}, timeout=45, **kwargs)
        response.raise_for_status()
        return response

    def check(response):
        data = response.json()
        if data.get('error'):
            raise RuntimeError(data['error'])
        return data

    with archive.open('rb') as package:
        check(route('marketplace/installer.upload', method='POST', files={'file': ('tbank.ocmod.zip', package, 'application/zip')}))
    listing = BeautifulSoup(route('marketplace/installer.list').text, 'html.parser')
    row = next(r for r in listing.select('tr') if 'Т-Банк Эквайринг' in r.get_text())
    button = next(b for b in row.select('[href]') if 'installer.install' in b['href'])
    next_url = urljoin(endpoint, button['href'])
    for _ in range(50):
        step = check(session.get(next_url, timeout=45))
        if step.get('next'):
            next_url = urljoin(endpoint, step['next'].replace('&amp;', '&'))
        else:
            break
    else:
        raise RuntimeError('Installer did not finish in 50 steps')
    check(route('extension/payment.install', params={'extension': 'tbank', 'code':'tbank'}))
    settings = route('extension/tbank/payment/tbank')
    panel = BeautifulSoup(settings.text, 'html.parser')
    if panel.select_one('#form-payment-tbank') is None or len(panel.select('.tbank-admin-nav a')) < 7:
        raise RuntimeError('Native admin payment settings did not render all seven tabs')
    print('PASS native archive upload, installer, payment activation and settings tabs')
    return session, endpoint, token


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('admin', help='URL of the disposable test admin')
    parser.add_argument('archive', type=Path)
    args = parser.parse_args()
    install(args.admin, args.archive, os.environ['OC4_TEST_USER'], os.environ['OC4_TEST_PASSWORD'])
