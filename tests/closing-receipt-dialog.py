"""Browser regression for the admin closing receipt. Set OC3_ROOT, TWIG_AUTOLOAD and optionally CHROMIUM_PATH."""
import os
from pathlib import Path
import subprocess
from urllib.parse import parse_qs, urlsplit
from unittest import TestCase, main

from playwright.sync_api import expect, sync_playwright


class ClosingReceiptDialogTest(TestCase):
    def test_delivery_feedback(self):
        fixtures = Path(__file__).parent / 'fixtures'
        assets = Path(os.environ['OC3_ROOT']) / 'catalog/view/javascript'
        files = {
            '/jquery.js': assets / 'jquery/jquery-2.1.1.min.js',
            '/bootstrap.js': assets / 'bootstrap/js/bootstrap.min.js',
            '/bootstrap.css': assets / 'bootstrap/css/bootstrap.min.css',
        }
        missing = 'Т-Банк не нашёл кассу для тестового терминала.'
        cases = [
            ({'Success': False, 'receipt_outcome': 'cashbox_missing', 'ErrorCode': '9999', 'Message': missing}, 'Закрывающий чек не принят', '9999'),
            ({'Success': True, 'receipt_outcome': 'accepted', 'ErrorCode': '0'}, 'Т-Банк принял запрос', 'проверить в кассе'),
            ({'Success': False, 'receipt_outcome': 'review', 'Message': 'Сверьте чек в кассе.'}, 'требует сверки', 'Сверьте чек'),
            (None, 'требует сверки', 'очередь документов'),
            ({'Success': False, 'error': 'Сверьте состав заказа.'}, 'Отправка закрывающего чека', 'Сверьте состав'),
        ]
        with sync_playwright() as pw:
            browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
            for view in ('order', 'list'):
                html = subprocess.check_output(['php', str(fixtures / 'closing-receipt-dialog.php'), view])
                for answer, title, detail in cases:
                    with self.subTest(view=view, answer=answer):
                        p = browser.new_page()
                        errors, actions, refreshes = [], [], []
                        p.on('pageerror', lambda error: errors.append(str(error)))

                        def route(r):
                            path = urlsplit(r.request.url).path
                            if path == '/':
                                r.fulfill(body=html, content_type='text/html; charset=utf-8')
                            elif path in files:
                                r.fulfill(path=files[path])
                            elif path == '/items':
                                r.fulfill(json={'success': True, 'items': [], 'transaction': {
                                    'payment_id': '42', 'order_id': 1, 'status': 'CONFIRMED', 'remaining_kop': 104000,
                                    'closing_cashbox_message': missing,
                                }})
                            elif path == '/action':
                                actions.append(parse_qs(r.request.post_data))
                                if answer is None:
                                    r.abort()
                                else:
                                    r.fulfill(json=answer)
                            elif path in ('/panel', '/list'):
                                refreshes.append(path)
                                r.fulfill(json={'success': True, 'transactions': [],
                                                'html': '<div id="tbank-order-panel" data-order-id="1"></div>'})
                            else:
                                r.abort()

                        p.route('**/*', route)
                        try:
                            p.goto('https://shop.invalid/' + ('#tab-transactions' if view == 'list' else ''))
                            # OpenCart's asynchronous API login clears all Bootstrap alerts on the order page.
                            p.evaluate("$('.alert').remove()")
                            p.locator('button[data-action="closing_receipt"]').first.click()
                            dialog = p.get_by_role('dialog')
                            expect(dialog.locator('.tbank-txm-callout:visible')).to_contain_text(missing)
                            submit = dialog.get_by_role('button', name='Отправить закрывающий чек')
                            expect(submit).to_be_enabled()
                            submit.evaluate("button => { button.click(); button.click(); }")
                            expect(dialog.locator('.tbank-txm-title')).to_contain_text(title)
                            editable = answer and 'error' in answer
                            feedback = dialog.get_by_role('alert' if editable else 'status')
                            expect(feedback).to_be_visible()
                            expect(feedback).to_contain_text(detail)
                            p.evaluate("$('.alert').remove()")
                            expect(feedback).to_be_visible()
                            if editable:
                                expect(submit).to_be_enabled()
                            else:
                                expect(submit).to_have_count(0)
                                expect(dialog.get_by_role('button', name='Закрыть', exact=True).last).to_be_visible()
                                p.wait_for_function("() => !$('#tbank-order-panel[aria-busy], #tbank-tx-tbody[aria-busy]').length")
                                self.assertIn('/panel' if view == 'order' else '/list', refreshes)
                            self.assertEqual(len(actions), 1)
                            self.assertEqual(actions[0]['payment_id'], ['42'])
                            self.assertEqual(actions[0]['action'], ['closing_receipt'])
                            self.assertFalse(errors, errors)
                        finally:
                            p.close()
            browser.close()


if __name__ == '__main__':
    main()
