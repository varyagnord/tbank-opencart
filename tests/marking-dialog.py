"""Chromium regression for marking settings and both order dialogs. Uses the same environment as closing-receipt-dialog.py."""
import json
import os
import subprocess
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright


fixtures = Path(__file__).parent / 'fixtures'
assets = Path(os.environ['OC3_ROOT']) / 'catalog/view/javascript'
static = {'/jquery.js': assets / 'jquery/jquery-2.1.1.min.js',
          '/bootstrap.js': assets / 'bootstrap/js/bootstrap.min.js',
          '/bootstrap.css': assets / 'bootstrap/css/bootstrap.min.css'}


def open_view(browser, view, mode, width=1080, gtin='', qty=2, requirement='required'):
    page = browser.new_page(viewport={'width': width, 'height': 820})
    page.set_default_timeout(4500)
    errors, checks, sends = [], [], []
    page.on('pageerror', lambda error: errors.append(str(error)))
    html = subprocess.check_output(['php', str(fixtures / 'closing-receipt-dialog.php'), view, mode])
    def route(request):
        path = urlsplit(request.request.url).path
        form = parse_qs(request.request.post_data or '')
        if path == '/':
            request.fulfill(body=html, content_type='text/html; charset=utf-8')
        elif path in static:
            request.fulfill(path=static[path])
        elif path == '/product-search':
            request.fulfill(json={'rows':[{'product_id':42,'name':'Обувь','model':'RS-01','mark_requirement':'required','mark_source':'attribute'}]})
        elif path == '/items' and form.get('operation') == ['check_mark']:
            code = form['code'][0]
            checks.append(code)
            if code == 'waiting01' and checks.count(code) == 1:
                request.fulfill(json={'success':True,'pending':True})
            else:
                request.fulfill(json={'success':code != 'denied01','error':'Продажа запрещена','ttl':300})
        elif path == '/items':
            request.fulfill(json={'success':True,'fiscal':{'enabled':True,'marking_enabled':True,'strict_marking':True,'marking_mode':mode},
                'items':[{'name':'Товар','order_product_id':3,'quantity':qty,'line_total_kop':104000,'unit_price_kop':52000,'mark_requirement':requirement,'mark_gtin':gtin}],
                'transaction':{'payment_id':'42','order_id':1,'status':'CONFIRMED','remaining_kop':104000,'amount_kop':104000,'closing_rows':2,'closing_row_limit':100},'shipping':{'available':False}})
        elif path == '/action':
            sends.append(form)
            request.fulfill(json={'Success':False,'receipt_outcome':'mark_denied','ErrorCode':'123','Message':'Проверьте марки.'})
        elif path in ('/panel','/list'):
            request.fulfill(json={'success':True,'transactions':[],'html':'<div></div>'})
        else:
            request.abort()
    page.route('**/*',route)
    page.goto('https://shop.invalid/' + ('#tab-transactions' if view == 'list' else ''))
    return page, errors, checks, sends


def check_help(page, key):
    button = page.locator('[data-help-id="mark_' + key + '"]:visible').first
    button.focus()
    expect(button.locator('..').locator('[role=tooltip]')).to_be_visible()
    button.press('Enter')
    portal = page.locator('#tbank-help-portal')
    expect(portal).to_be_visible()
    portal.get_by_role('tab', name='Кейсы', exact=False).click()
    expect(portal.locator('.tbank-hp-case-text').first).to_be_visible()
    box = portal.bounding_box()
    assert box['x'] >= 0 and box['x'] + box['width'] <= page.viewport_size['width'] + 1
    page.keyboard.press('Escape')
    expect(portal).to_be_hidden()
    expect(button).to_be_focused()


with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
    for width, connection in ((390,'unverified'), (1080,'verified')):
        page, errors, _, _ = open_view(browser,'settings',connection,width)
        expect(page.locator('#tbank-stale-controller-notice')).to_have_count(0)
        pane = page.locator('#tb-mark-mode').evaluate("e => e.closest('.tab-pane').id")
        page.locator('a[href="#'+pane+'"]').first.click()
        option = page.locator('#tb-mark-mode option[value=registration]')
        expect(page.locator('#tb-mark-mode')).to_have_value('scan')
        if connection == 'unverified':
            expect(option).to_be_disabled()
        else:
            expect(option).to_be_enabled()
            page.locator('#tb-mark-mode').select_option('registration')
            expect(page.locator('#tb-mark-provider')).to_be_hidden()
            expect(page.locator('#tb-mark-mode-hint')).to_contain_text('АТОЛ Онлайн')
            page.locator('#tb-mark-mode').select_option('scan')
        for provider in ('atol','cloud','business'):
            page.locator('#tb-mark-provider').select_option(provider)
            for btn in page.locator('#tb-mark-scan-settings [data-help-id]:visible').all():
                check_help(page,btn.get_attribute('data-help-id').removeprefix('mark_'))
        check_help(page,'mode')
        check_help(page,'readiness')
        check_help(page,'rules')
        page.locator('#tb-mark-config summary').click()
        page.locator('#tb-mark-attr').select_option('2')
        page.locator('#tb-mark-product-search').fill('RS')
        expect(page.locator('#tb-mark-product-results button').first).to_be_visible()
        expect(page.locator('#tb-mark-product-results')).to_contain_text('атрибут каталога')
        expect(page.locator('#tb-mark-product-results')).to_contain_text('без признака: 0')
        for key in ('source','yes','no','language','categories','category_search','product_search','marked','plain',
                    'default_plain','set_required','set_plain','gtin_mode'):
            check_help(page,key)
        page.get_by_role('button',name='Нужен код',exact=True).click()
        expect(page.locator('#tb-mark-marked')).to_have_value('42')
        assert not errors, errors
        page.close()
    for view in ('order','list'):
        for requirement in ('plain','required','unknown'):
            page, errors, checks, sends = open_view(browser,view,'registration',390,qty=0.5,requirement=requirement)
            page.evaluate("$(document).on('shown.bs.modal', '.tbank-txm', function() { this.dataset.ready = 'true'; })")
            page.locator('button[data-action="closing_receipt"]').first.click()
            expect(page.locator('.tbank-txm[data-ready=true]')).to_be_visible()
            dialog = page.locator('.modal:visible').last
            submit = dialog.locator('[id$="-submit"]')
            expect(dialog.locator('.tbank-txm-mark-input')).to_have_count(1)
            if requirement == 'unknown':
                expect(submit).to_be_disabled()
                expect(dialog.get_by_label('Числитель')).to_be_hidden()
            else:
                if requirement == 'plain':
                    dialog.get_by_role('button', name='Добавить код с упаковки', exact=True).click()
                dialog.locator('.tbank-txm-mark-input').fill('valid001')
                expect(submit).to_be_disabled()
                dialog.get_by_label('Числитель').fill('1')
                dialog.get_by_label('Знаменатель').fill('3')
                expect(submit).to_be_disabled()
                dialog.get_by_label('Знаменатель').fill('2')
                expect(submit).to_be_enabled()
                check_help(page,'fraction')
                submit.click()
                expect(dialog.get_by_text('Проверьте марки.', exact=True)).to_be_visible()
                assert json.loads(sends[0]['marking_json'][0])['3'] == {'codes':['valid001'],'numerator':1,'denominator':2}
            assert not errors, errors
            page.close()
        for mode in ('scan','registration'):
            page, errors, checks, sends = open_view(browser,view,mode,390 if mode == 'registration' else 1080)
            page.evaluate("$(document).on('shown.bs.modal', '.tbank-txm', function() { this.dataset.ready = 'true'; })")
            page.locator('button[data-action="closing_receipt"]').first.click()
            expect(page.locator('.tbank-txm[data-ready=true]')).to_be_visible()
            dialog = page.locator('.modal:visible').last
            submit = dialog.locator('[id$="-submit"]')
            expect(dialog.locator('.js-tbank-closing-rows')).to_contain_text('2 из 100')
            check_help(page,'receipt_rows')
            scan = dialog.locator('.tbank-txm-mark-input')
            if not scan.count():
                dialog.locator('[id$="-items-body"] input[type=checkbox]').first.check()
            expect(dialog.get_by_label('Числитель')).to_have_count(0)
            check_help(page,'scan_field')
            scan.fill('valid001')
            expect(submit).to_be_disabled()
            expect(dialog.locator('.js-tbank-mark-badge')).to_contain_text('отсканировано: 1')
            scan.fill('valid001\nvalid001')
            expect(submit).to_be_disabled()
            if mode == 'scan':
                scan.fill('valid001\ndenied01')
                expect(dialog.locator('.js-tbank-mark-badge')).to_contain_text('Продажа запрещена')
                expect(submit).to_be_disabled()
                check_help(page,'retry')
                before = len(checks)
                scan.fill('waiting01\nvalid002')
                expect(submit).to_be_enabled()
                assert checks[before:] == ['waiting01','valid002','waiting01']
            scan.fill('valid001\nvalid002')
            expect(submit).to_be_enabled()
            expect(dialog.locator('.js-tbank-mark-badge')).to_contain_text(
                'проверит касса при регистрации' if mode == 'registration' else 'Проверено кассой')
            submit.click()
            expect(dialog.get_by_text('Проверьте марки.', exact=True)).to_be_visible()
            expect(scan).to_have_value('valid001\nvalid002')
            expect(scan).to_be_focused()
            assert dialog.locator('.modal-content').evaluate('e => e.scrollWidth <= e.clientWidth + 1')
            box = submit.bounding_box()
            assert box['x'] >= 0 and box['x'] + box['width'] <= page.viewport_size['width'] + 1
            expect(submit).to_be_disabled()
            if os.getenv('TBANK_SCREENSHOT_DIR') and mode == 'registration':
                page.screenshot(path=str(Path(os.environ['TBANK_SCREENSHOT_DIR']) / f'{view}-denied.png'))
            scan.fill('valid001\nvalid003')
            expect(submit).to_be_enabled()
            assert len(sends) == 1 and sends[0]['marking_mode'] == [mode] and bool(checks) == (mode == 'scan')
            assert not errors, errors
            page.close()
    page, errors, checks, sends = open_view(browser, 'list', 'registration', 390, gtin='00036000291452')
    check_help(page, 'fiscal_queue')
    for label in ('Отправить из OpenCart', 'Сверить чек с кассой', 'Оформить в кассе'):
        expect(page.get_by_role('button', name=label, exact=True)).to_be_visible()
    page.locator('button[data-action="closing_receipt"]').first.click()
    dialog = page.locator('.modal:visible').last
    scan = dialog.locator('.tbank-txm-mark-input')
    submit = dialog.locator('[id$="-submit"]')
    check_help(page, 'gtin_scan')
    scan.fill('010000009638507421Serial1\n010003600029145221Serial2')
    expect(dialog.locator('.js-tbank-mark-badge')).to_contain_text('относится к другому товару')
    expect(submit).to_be_disabled()
    scan.fill('010003600029145221Serial1\n]d2010003600029145221Serial1')
    expect(dialog.locator('[id$="-summary-sub"]')).to_contain_text('повторяющиеся коды')
    expect(submit).to_be_disabled()
    scan.fill('010003600029145221Serial1\n(01)00036000291452(21)Serial2')
    expect(submit).to_be_enabled()
    assert not errors and not sends and not checks
    if os.getenv('TBANK_SCREENSHOT_DIR'):
        page.screenshot(path=str(Path(os.environ['TBANK_SCREENSHOT_DIR']) / 'gtin-phone.png'))
    page.close()
    browser.close()
    print('Settings help, phone and desktop layouts, both modes and order entry points verified.')
