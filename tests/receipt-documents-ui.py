"""Receipt actions on the actual order template at phone and desktop sizes."""
import json
import os
import subprocess
from pathlib import Path
from urllib.parse import parse_qs, urlsplit
from playwright.sync_api import expect, sync_playwright

core = Path(os.environ['OC3_ROOT']) / 'catalog/view/javascript'
assets = {'/jquery.js': core/'jquery/jquery-2.1.1.min.js', '/bootstrap.js': core/'bootstrap/js/bootstrap.min.js',
          '/bootstrap.css': core/'bootstrap/css/bootstrap.min.css'}
html = subprocess.check_output(['php', str(Path(__file__).parent/'fixtures/closing-receipt-dialog.php'), 'order', 'documents'])
with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
    for width in (320, 390, 1080):
        page = browser.new_page(viewport={'width': width, 'height': 820}, permissions=['clipboard-read', 'clipboard-write'])
        errors, mails = [], []
        page.on('pageerror', lambda error: errors.append(str(error)))
        def route(r):
            address = urlsplit(r.request.url)
            if address.hostname == 'receipts.ru':
                r.fulfill(body='<p>Тестовый оригинал</p>', content_type='text/html; charset=utf-8')
            elif address.path in assets:
                r.fulfill(path=assets[address.path])
            elif address.path == '/document':
                post = parse_qs(r.request.post_data, keep_blank_values=True)
                if post['action'] == ['label']:
                    doc = json.loads(icons.last.get_attribute('data-document'))
                    doc.update(kind='sale', title='Чек полного расчёта · ФД 25')
                    r.fulfill(json={'success':True, 'document':doc})
                else:
                    mails.append(post)
                    r.fulfill(json={'success':True, 'message':'Письмо передано почтовой службе.'})
            else:
                r.fulfill(body=html, content_type='text/html; charset=utf-8')
        page.route('**/*', route)
        page.goto('https://shop.invalid/')
        icons = page.locator('.tbank-document-icon')
        expect(icons).to_have_count(3)
        before = icons.first.evaluate("e => getComputedStyle(e).color")
        icons.first.hover()
        tip = page.locator('#tbank-document-tip')
        expect(tip).to_be_hidden(timeout=120)
        expect(tip).to_have_text('Чек предоплаты · ФД 23')
        expect(tip).to_be_visible()
        assert icons.first.evaluate("e => getComputedStyle(e).color") != before
        assert tip.bounding_box()['y'] < icons.first.bounding_box()['y']
        page.mouse.move(0, 0)
        icons.first.focus()
        page.keyboard.press('Tab')
        expect(icons.nth(1)).to_be_focused()
        expect(tip).to_have_text('Закрывающий чек · ФД 24')
        page.keyboard.press('Enter')
        dlg = page.get_by_role('dialog', name='Закрывающий чек · ФД 24')
        expect(dlg).to_be_visible()
        expect(dlg.get_by_role('button', name='Закрыть окно чека')).to_be_focused()
        box = dlg.locator('.modal-dialog').bounding_box()
        assert 0 < box['x'] and box['x'] + box['width'] < width
        if width >= 768:
            assert box['width'] <= 410 and abs(2 * box['x'] + box['width'] - width) <= 2
        assert dlg.locator('.modal-body').evaluate('el => el.scrollWidth <= el.clientWidth')
        expect(dlg.locator('dl > div').last).to_have_text('Итого730,00 ₽')
        expect(dlg.get_by_role('link', name='Открыть у оператора')).to_have_attribute('href', 'https://receipts.ru/fixture24')
        expect(dlg.get_by_role('link', name='Проверить в ФНС')).to_have_count(0)
        shots = os.getenv('TBANK_SCREENSHOTS')
        if shots:
            Path(shots).mkdir(parents=True, exist_ok=True)
            page.screenshot(path=str(Path(shots)/f'order-receipt-{width}.png'))
        dlg.get_by_role('button', name='Скопировать чек').click()
        expect(dlg.get_by_role('status')).to_have_text('Скопировано.')
        copied = page.evaluate('navigator.clipboard.readText()')
        assert 'ФД: 24' in copied and 'https://receipts.ru/fixture24' in copied
        dlg.get_by_role('button', name='Отправить по e-mail').evaluate('e=>{e.click();e.click()}')
        expect(dlg.get_by_role('status')).to_contain_text('Письмо передано')
        assert len(mails) == 1 and mails[0]['document_id'] == ['0000000000000001-24']
        assert dlg.get_by_text('Получатель из заказа: buyer@example.invalid').is_visible()
        expect(dlg.frame_locator('iframe').get_by_text('Тестовый оригинал')).to_be_visible()
        dlg.get_by_role('button', name='Закрыть окно чека').focus()
        page.keyboard.press('Escape')
        expect(icons.nth(1)).to_be_focused()
        icons.last.click()
        body = page.locator('#tbank-document-modal')
        expect(body.get_by_role('button', name='Отправить по e-mail')).to_be_disabled()
        expect(body.get_by_role('link',name='Открыть у оператора')).to_be_hidden()
        body.locator('summary').click()
        body.locator('select').select_option('sale')
        help_button = body.get_by_role('button', name='Подсказка: Вид по оригиналу')
        help_button.click()
        portal = body.locator('#tbank-help-portal')
        expect(portal.locator('.tbank-hp-opt.is-active')).to_contain_text('Чек полного расчёта')
        portal.get_by_role('tab', name='Кейсы (1)').click()
        expect(portal).to_contain_text('Предоплата и передача товара')
        page.keyboard.press('Escape')
        expect(help_button).to_be_focused()
        body.get_by_role('button', name='Сохранить вид').click()
        expect(body.get_by_role('status')).to_have_text('Вид чека сохранён.')
        expect(icons.last).to_have_attribute('aria-label', 'Чек полного расчёта · ФД 25')
        assert not errors, errors
        page.close()
    browser.close()
print('Order receipt desktop/mobile, two documents, delayed tooltip, keyboard, copy, mail and original preview passed.')
