"""Render the packaged presenter with OpenCart's own theme and synthetic orders."""
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import zipfile

from playwright.sync_api import sync_playwright

archive = next(Path(sys.argv[1]).glob('tochka/*23-3x*.zip'))
screens = Path(sys.argv[2]) if len(sys.argv)>2 else None
errors = []
with tempfile.TemporaryDirectory() as work, sync_playwright() as pw:
    with zipfile.ZipFile(archive) as source:
        source.extractall(work)
    browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
    for stem in ('payment','scan','recover','vault'):
        args = ['php','tests/payment-panel.php',work+'/upload/system/library/tochka']
        if stem!='payment':
            args.append(stem)
        html = Path(work)/(stem+'.html')
        html.write_bytes(subprocess.check_output(args))
        for width in (1280,390,320):
            page = browser.new_page(viewport={'width':width,'height':980},locale='ru-RU',
                                    device_scale_factor=1.5 if width==1280 else 1)
            page.on('pageerror',lambda error: errors.append(str(error)))
            page.set_default_timeout(3000)
            page.goto(html.as_uri())
            page.evaluate('document.fonts.ready')
            if stem=='vault':
                fiscal=page.locator('[name=payment_tochka_fiscal]')
                assert fiscal.locator('option').count()==1
                check=page.locator('[name=payment_tochka_checked]').last
                assert abs(check.bounding_box()['x']-fiscal.bounding_box()['x'])<5
                if screens:
                    page.locator('.acq-settings').screenshot(path=screens/f'fiscal-{width}.png')
                page.locator('.acq-vault summary').focus()
                page.keyboard.press('Enter')
                for code in ('atol','digital','evotor','cloud','komtet','ferma'):
                    page.locator('#box_provider').select_option(code)
                    assert page.locator('#box_group').is_visible()==(code not in ('cloud','ferma'))
                    assert page.locator('#box_marking').is_visible()==(code!='digital')
                    page.locator('#box_password').fill('secret-test')
                    assert page.evaluate('new FormData(document.getElementById("acq-box")).get("box[password]")')=='secret-test'
                    assert not page.evaluate('new FormData(document.getElementById("form-payment-tochka")).has("box[password]")')
                    assert page.evaluate('document.documentElement.scrollWidth')<=width
                page.locator('#box_password').fill('')
                page.locator('#box_password').blur()
                if screens:
                    page.locator('.acq-vault').screenshot(path=screens/f'vault-{width}.png')
                page.close()
                continue
            assert page.evaluate('document.documentElement.scrollWidth')<=width
            assert page.locator('.acq-day span').inner_text()=='24.12.2026'
            assert page.locator('.acq-phase').inner_text()=='Оплачен'
            assert page.locator('.acq-scan').count()==int(stem=='scan')
            if screens:
                screens.mkdir(exist_ok=True,parents=True)
                page.locator('.acq-settings').screenshot(path=screens/f'{stem}-{width}.png')
                if width==1280:
                    page.locator('.acq-payments').screenshot(path=screens/f'{stem}-workspace.png')
            if stem=='scan':
                page.locator('[data-price]').fill('2')
                scan = page.locator('.acq-scan textarea')
                scan.fill('010003600029145221Unit01\x1d93Crypto\n010003600029145221Unit01\x1d93Other')
                assert page.locator('.acq-scan small').inner_text()=='Повтор кода'
                scan.fill('010003600029145221Unit01\x1d93Crypto\n010003600029145221Unit02\x1d93Other')
                assert page.locator('.acq-scan small').inner_text()=='Отсканировано 2 из 2'
                btn=page.locator('[data-help-id=scan]')
                btn.focus()
                page.keyboard.press('Enter')
                portal=page.locator('#tochka-help-portal')
                portal.get_by_role('tab').last.click()
                assert 'упаковки' in portal.inner_text()
                page.keyboard.press('Escape')
                assert btn.evaluate('el => el===document.activeElement')
            recovery=page.locator('[name=receipt_reference]')
            assert recovery.count()==int(stem=='recover')
            if stem=='recover':
                assert 'privateFixture' not in page.content()
                assert 'CloudKassir' in page.locator('#acq-fiscal').text_content()
                assert recovery.evaluate('el => !!el.form')
                recovery.fill('390d820e-25fb-4b9e-9865-69136ed91fab')
                page.locator('[data-help-id=receipt_reference]').click()
                assert 'Сверка документа' in page.locator('#tochka-help-portal').inner_text()
                page.keyboard.press('Escape')
            tabs=page.locator('.acq-tabs a')
            for index in range(tabs.count()):
                tabs.nth(index).click()
                assert tabs.nth(index).get_attribute('aria-selected')=='true'
                assert page.evaluate('document.documentElement.scrollWidth')<=width
            tabs.nth(3).click()
            choices=page.locator('#acq-object option[value=marked]')
            assert choices.count()==int(stem=='scan')
            if stem=='scan':
                assert choices.is_disabled()
                page.locator('#acq-fiscal').select_option('advance')
                assert choices.is_enabled()
                page.locator('#acq-object').select_option('marked')
                page.locator('#acq-fiscal').select_option('bank')
                assert not page.locator('#acq-object').evaluate('el => el.checkValidity()')
            page.close()
    browser.close()
    assert not errors,errors
print('Packaged panel, narrow screens, date, scan counters, keyboard and examples passed.')
