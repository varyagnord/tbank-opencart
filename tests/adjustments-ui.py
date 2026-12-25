"""Check the real Twig pages, including the AJAX refresh and decimal input functions."""
import os
from pathlib import Path
import re
import subprocess
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright, expect

fixtures = Path(__file__).parent / 'fixtures'
assets = Path(os.environ['OC3_ROOT']) / 'catalog/view/javascript'
static = {'/jquery.js': assets/'jquery/jquery-2.1.1.min.js',
          '/bootstrap.js': assets/'bootstrap/js/bootstrap.min.js',
          '/bootstrap.css': assets/'bootstrap/css/bootstrap.min.css'}
cases = {'1 234,50': 123450, '1\u00a0234.5': 123450, '0.01': 1, '1e2': 0, '1 2': 0, '0.009': 0, '-1': 0}

with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
    for view in ('order', 'list'):
        html = subprocess.check_output(['php', str(fixtures/'closing-receipt-dialog.php'), view, 'release-only'], text=True)
        page = browser.new_page()
        errors = []
        page.on('pageerror', lambda error: errors.append(str(error)))

        def respond(route):
            path = urlsplit(route.request.url).path
            if path == '/':
                route.fulfill(body=html, content_type='text/html;charset=utf-8')
            elif path in static:
                route.fulfill(path=static[path])
            elif path == '/list':
                route.fulfill(json={'success': True, 'transactions': [
                    {'payment_id': '78', 'order_id': 2, 'amount': 1000, 'status': 'AUTHORIZED', 'can_release': True},
                    {'payment_id': '79', 'order_id': 3, 'amount': 1000, 'status': 'AUTHORIZED', 'can_capture': True}
                ]})
            else:
                route.fulfill(json={})

        page.route('**/*', respond)
        page.goto('http://qa.invalid/')
        parser = re.search(r'function parseRubToKop\(raw\).*?\n    }', html, re.S).group()
        for value, expected in cases.items():
            assert page.evaluate('(' + parser + ')', value) == expected, (view, value)

        def actions(pid, capture, release):
            for name, enabled in [('confirm', capture), ('cancel', release)]:
                control = page.locator(f'[data-action="{name}"][data-payment-id="{pid}"]')
                expect(control).to_have_count(int(enabled), timeout=3000)
                if enabled and name == 'cancel':
                    expect(control).to_have_text('Отменить холд')

        actions(77, False, True)
        if view == 'list':
            page.locator('.js-tbank-tx-filter').first.evaluate('button => button.click()')
            actions(78, False, True)
            actions(79, True, False)
        assert not errors, errors
        page.close()
    browser.close()
print('Order, transactions, AJAX action isolation and decimal inputs passed.')
