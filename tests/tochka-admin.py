"""Read-only browser checks on disposable QA stores with a synthetic paid order."""
import ipaddress
import os
from pathlib import Path
import re
import sys
from urllib.parse import urljoin, urlparse, parse_qs

from playwright.sync_api import sync_playwright


def verify(browser, version, host, out):
    ip = ipaddress.IPv4Address(host)
    if not ip.is_private or ip.is_link_local:
        raise ValueError('Use the isolated QA network')
    admin = 'ad3min' if version == '4' else 'admin'
    base = f'http://{ip}/{admin}/index.php'
    context = browser.new_context(viewport={'width': 1366, 'height': 900})
    page = context.new_page()
    page.set_default_timeout(12000)
    errors = []
    page.on('pageerror', lambda error: errors.append(type(error).__name__))
    page.route('**/*', lambda route: route.continue_() if urlparse(route.request.url).hostname == host else route.abort())
    login = base + '?route=common/login'
    if version == '4':
        page.goto(login, wait_until='domcontentloaded')
        login = urljoin(login, page.locator('form[action]').first.get_attribute('action'))
    assert login.startswith(base)
    result = context.request.post(login, form={'username': os.environ['QA_USER'], 'password': os.environ['QA_PASSWORD']},
                                  max_redirects=0)
    key = 'user_token' if version in ('3', '4') else 'token'
    dest = result.json()['redirect'] if version == '4' else result.headers['location']
    token = parse_qs(urlparse(dest).query)[key][0]
    route = {'21': 'payment/tochka', '4': 'extension/tochka/payment/tochka'}.get(version, 'extension/payment/tochka')
    suffix = f'&{key}={token}&order_id=42012'
    page.goto(base + '?route=' + route + suffix, wait_until='domcontentloaded', timeout=40000)
    card = page.locator('#acq-order')
    assert card.locator('[data-price]').count() == 0
    assert card.locator('button[value=refund]').count() == 1
    assert 'полный возврат' in card.inner_text()
    assert os.environ['QA_TOKEN_MARKER'] not in page.content()
    assert 'задайте TOCHKA_TOKEN' not in page.locator('body').inner_text()
    tabs = page.locator('.acq-tabs a')
    assert tabs.evaluate_all('(links) => links.map(a=>a.hash)') == [
        '#tab-connection', '#tab-payment', '#tab-statuses', '#tab-fiscal', '#tab-transactions', '#tab-logs', '#tab-guide']
    assert card.is_visible() and not page.locator('.acq-save').is_visible()
    card.screenshot(path=str(out / f'{version}-card.png'))
    tabs.nth(4).press('ArrowLeft')
    assert page.locator('#tab-fiscal').is_visible()
    assert page.get_by_role('heading', name='Фискализация', exact=True).count() == 1
    page.locator('#acq-fiscal').select_option('advance')
    assert page.locator('#acq-timezone').is_visible()
    page.locator('#acq-fiscal').select_option('bank')
    assert not page.locator('#acq-timezone').is_visible()
    assert not re.search(r'(?:Warning|Notice|Deprecated|Fatal error):', page.locator('body').inner_text())
    for width in (1366, 390):
        page.mouse.move(2, 2)
        page.evaluate('document.activeElement.blur()')
        page.set_viewport_size({'width': width, 'height': 900})
        page.wait_for_timeout(400)
        for index, name in enumerate(('connection', 'payment', 'statuses', 'fiscal', 'transactions', 'logs', 'guide')):
            tabs.nth(index).click()
            assert page.locator('.acq-pane:visible').count() == 1
            assert page.locator('#tab-' + name).is_visible()
            assert page.evaluate('document.body.scrollWidth') <= width, (width, name)
            page.evaluate('document.activeElement.blur()')
            page.mouse.move(2, 2)
            if name not in ('transactions', 'logs', 'guide'):
                save = page.locator('.acq-save button[value=save]').bounding_box()
                hint = page.locator('.acq-save button[data-help-id=save]').bounding_box()
                assert save['y'] <= hint['y'] <= save['y'] + save['height']
            if version == '3':
                page.screenshot(path=str(out / f'{version}-{name}-{width}.png'), full_page=True)
        tabs.first.click()
        page.evaluate('document.activeElement.blur()')
        page.mouse.move(2, 2)
        if width > 1000:
            menu = page.locator('#column-left').first.bounding_box()
            title = page.locator('.acq-page h1').bounding_box()
            assert not menu or menu['x'] + menu['width'] <= title['x']
        assert page.evaluate('document.body.scrollWidth') <= width
        page.screenshot(path=str(out / f'{version}-tochka-{width}.png'), full_page=True)
        tabs.nth(1).click()
        help_button = page.locator('.tochka-help-btn[data-help-id=channel]')
        help_button.focus()
        tip = help_button.locator('..').locator('[role=tooltip]').bounding_box()
        assert tip and tip['x'] >= 0 and tip['x'] + tip['width'] <= width, tip
        help_button.press('Enter')
        page.locator('#tochka-help-portal.is-open').wait_for()
        page.get_by_role('tab', name=re.compile('ример|ейс')).first.click()
        page.keyboard.press('Escape')
        page.locator('#acq-channel').select_option('sbp')
        assert page.locator('#acq-flow option[value=hold]').is_disabled()
        help_button.click()
        page.locator('#tochka-help-portal.is-open').wait_for()
        assert 'СБП' in page.locator('#tochka-help-portal').inner_text()
        page.keyboard.press('Escape')
        page.locator('#acq-channel').select_option('card')
        assert page.locator('#acq-flow option[value=hold]').is_enabled()
    tabs.nth(4).click()
    assert page.locator('#acq-find').count() == 1
    page.locator('button[form=acq-find]').click()
    page.wait_for_load_state('domcontentloaded')
    assert card.is_visible() and '42012' in card.inner_text()
    bank_route = route.replace('tochka','tbank')
    page.goto(base + '?route=' + bank_route + suffix, wait_until='domcontentloaded', timeout=40000)
    bank_tabs = page.locator('.acq-tabs a')
    assert bank_tabs.count() == 7
    bank_tabs.first.press('ArrowRight')
    assert page.locator('#tab-payment').is_visible()
    bank_tabs.nth(1).press('Home')
    assert page.locator('#tab-connection').is_visible()
    assert page.locator('#acq-status').is_visible()
    assert page.locator('[data-help-id=module_status]').count() == 1
    status_help = page.locator('[data-help-id=module_status]')
    status_help.focus()
    status_help.press('Enter')
    page.locator('#tbank-help-portal.is-open').wait_for()
    page.keyboard.press('Escape')
    assert status_help.evaluate('el => el === document.activeElement')
    if version == '3':
        page.mouse.move(2, 2)
        page.evaluate('document.activeElement.blur()')
        for width in (390,1366):
            page.set_viewport_size({'width':width,'height':900})
            page.wait_for_timeout(400)
            page.locator('.acq-tabs').screenshot(path=str(out / f'{version}-tbank-{width}.png'))
    assert page.locator('#tab-statuses select.js-tbank-order-status-select').count() == 6
    # Stub only within the current page. Never POST even to the disposable shop.
    assert page.evaluate("""async () => {
        const $ = window.jQuery, original = $.ajax, calls = [];
        const button = $('#btn-tbank-apply'), form = $('#form-payment-tbank');
        const status = $('#tab-statuses select.js-tbank-order-status-select').first();
        const value = status.find('option').last().val();
        const pending = () => button.prop('disabled') && form.attr('aria-busy') === 'true';
        $.ajax = options => {
            const response = $.Deferred();
            calls.push({options, response});
            return response.promise();
        };
        try {
            button.triggerHandler('click');
            button.triggerHandler('click');
            if (!pending() || calls.length !== 1) return false;
            const apply = calls[0].options.data.filter(field => field.name === 'apply');
            if (apply.length !== 1 || apply[0].value !== 'inline') return false;
            calls[0].response.reject({}, 'timeout');
            if (button.prop('disabled') || form.attr('aria-busy')) return false;
            button.triggerHandler('click');
            if (!pending() || calls.length !== 2) return false;
            const settings = {};
            settings[status.attr('name')] = value;
            calls[1].response.resolve({success:true, settings});
            return !button.prop('disabled') && !form.attr('aria-busy') && status.val() === value;
        } finally {
            $.ajax = original;
        }
    }""")
    route = 'sale/order.info' if version == '4' else 'sale/order/info'
    page.goto(base + '?route=' + route + suffix, wait_until='domcontentloaded', timeout=40000)
    assert page.get_by_text('Открыть платёж', exact=True).count() == 1
    assert not errors, errors
    context.close()
    print(version, 'desktop, mobile, mode, permissions, card, order, help OK', flush=True)


if __name__ == '__main__':
    if os.environ.get('TOCHKA_DISPOSABLE') != 'yes' or len(sys.argv) < 3:
        sys.exit('Expected disposable QA environment, screenshot directory and version=address')
    target = Path(sys.argv[1])
    target.mkdir(exist_ok=True, parents=True)
    with sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=os.environ['CHROMIUM_PATH'])
        for argument in sys.argv[2:]:
            label, address = argument.split('=')
            assert label in ('21', '56', '74', '3', '4')
            verify(browser, label, address, target)
        browser.close()
