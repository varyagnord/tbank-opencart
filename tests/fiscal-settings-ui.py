import os
from pathlib import Path
import subprocess
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright, expect

fixtures = Path(__file__).parent / 'fixtures'
assets = Path(os.environ['OC3_ROOT']) / 'catalog/view/javascript'
static = {'/jquery.js': assets/'jquery/jquery-2.1.1.min.js',
          '/bootstrap.js': assets/'bootstrap/js/bootstrap.min.js',
          '/bootstrap.css': assets/'bootstrap/css/bootstrap.min.css'}
html = subprocess.check_output(['php', str(fixtures/'closing-receipt-dialog.php'), 'settings', 'legacy-vat'], text=True)
with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
    page = browser.new_page()
    errors = []
    page.on('pageerror', lambda error: errors.append(str(error)))

    def respond(route):
        path = urlsplit(route.request.url).path
        if path == '/':
            route.fulfill(body=html, content_type='text/html;charset=utf-8')
        elif path in static:
            route.fulfill(path=static[path])
        else:
            route.abort()

    page.route('**/*', respond)
    page.goto('http://fixture.test/')
    page.locator('a[href="#tab-fiscal"]').first.click(force=True, timeout=3000)
    assert not page.locator('[name$="fallback_email"]').count()
    for method, rate in [('full_prepayment','vat122'), ('full_payment','vat22'), ('full_prepayment','vat122')]:
        page.select_option('#input-tbank-payment-method',method, timeout=3000)
        for key in ('default','shipping'):
            field = page.locator('#input-tbank-'+key+'-vat')
            expect(field).to_have_value(rate)
            assert not field.locator('option[value="vat20"], option[value="vat120"]').count()
        expect(page.locator('[name="payment_tbank_tax_class_map[2]"]')).to_have_value('vat22')
    page.select_option('#input-tbank-shipping-vat','vat105')
    hint = page.locator('#tbank-vat-closing-hint')
    expect(hint).to_contain_text('Товары без назначенной ставки — 22/122 → 22%. Доставка — 5/105 → 5%.')
    page.select_option('#input-tbank-vat-mode','single')
    page.select_option('#input-tbank-default-vat','none')
    page.select_option('#input-tbank-shipping-vat','vat0')
    expect(hint).to_have_text('Товары — без НДС. Доставка — 0%.')
    assert not errors, errors
    browser.close()
    print('Fiscal form, VAT transitions and tax class passed')
