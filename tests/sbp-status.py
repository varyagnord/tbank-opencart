"""Run with Playwright for Python and Chromium. No shop or bank connection is used."""
import os
from pathlib import Path
from unittest import TestCase, main

from playwright.sync_api import expect, sync_playwright


class SbpStatusTest(TestCase):
    def test_expired_payment_must_settle_before_retry(self):
        assets = Path(__file__).resolve().parents[1] / 'upload/system/library/tbank/checkout'
        html = (assets / 'sbp.html').read_text()
        script = (assets / 'sbp.js').read_text()
        payment = {
            'payment_id': '42',
            'ttl_seconds': 3,
            'qr_payload': 'https://bank.invalid/payment',
        }
        status = {'status': 'NEW', 'paid': False, 'failed': False}

        with sync_playwright() as playwright:
            browser = playwright.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
            page = browser.new_page()
            page.route('https://shop.invalid/', lambda route: route.fulfill(
                content_type='text/html; charset=utf-8', body=html))
            page.route('https://shop.invalid/status?payment_id=42',
                       lambda route: route.fulfill(json=status))
            page.goto('https://shop.invalid/')
            page.clock.install()
            page.add_script_tag(content=script)
            page.evaluate("""payment => {
                window.retries = 0;
                window.TbankSbp(document.querySelector('.tb-sbp'), payment, {
                    statusUrl: '/status', multiple: true,
                    restore: retry => { if (retry) window.retries++; }
                });
            }""", payment)

            check = page.get_by_role('button', name='Я уже оплатил')
            retry = page.get_by_role('button', name='Получить новый QR-код')
            expect(check).to_be_hidden()
            with page.expect_response('**/status?payment_id=42'):
                page.clock.fast_forward(3000)
            expect(page.locator('[data-sbp=time]')).to_contain_text('истёк')
            expect(page.locator('[data-sbp=open]')).to_be_hidden()
            expect(check).to_be_visible()
            expect(retry).to_be_hidden()

            status.update(check_unavailable=True)
            with page.expect_response('**/status?payment_id=42'):
                check.click()
            expect(page.get_by_role('status')).to_contain_text('Не удалось')
            expect(retry).to_be_hidden()

            status.update(status='REJECTED', failed=True, check_unavailable=False,
                          reconcile_required=True)
            with page.expect_response('**/status?payment_id=42'):
                check.click()
            expect(check).to_be_enabled()
            expect(retry).to_be_hidden()

            status['reconcile_required'] = False
            with page.expect_response('**/status?payment_id=42'):
                check.click()
            expect(retry).to_be_visible()
            self.assertEqual(page.evaluate('window.retries'), 0)
            retry.click()
            self.assertEqual(page.evaluate('window.retries'), 1)
            browser.close()


if __name__ == '__main__':
    main()
