"""Both admin shells should open the correct public guide without submitting settings."""
import os
import subprocess
import sys
import tempfile
import zipfile
from pathlib import Path
from urllib.parse import urlsplit
from playwright.sync_api import sync_playwright

root = Path(os.environ['OC3_ROOT'])
assets = root / 'catalog/view/javascript'
static = {'/jquery.js': assets/'jquery/jquery-2.1.1.min.js',
          '/bootstrap.js': assets/'bootstrap/js/bootstrap.min.js',
          '/bootstrap.css': assets/'bootstrap/css/bootstrap.min.css'}
screens = Path(sys.argv[2]) if len(sys.argv)>2 else None
if screens:
    screens.mkdir(exist_ok=True,parents=True)
with tempfile.TemporaryDirectory() as work, sync_playwright() as pw:
    with zipfile.ZipFile(next(Path(sys.argv[1]).glob('tochka/*23-3x*.zip'))) as archive:
        archive.extractall(work)
    browser = pw.chromium.launch(executable_path=os.getenv('CHROMIUM_PATH'))
    for bank,topics in [('tbank','start terminal payments receipts refunds'),
                        ('tochka','start bank transactions fiscal marking')]:
        args = (['tests/fixtures/closing-receipt-dialog.php','settings'] if bank=='tbank'
                else ['tests/payment-panel.php',work+'/upload/system/library/tochka'])
        html = subprocess.check_output(['php',*args],text=True)
        for width in (1280,390,320):
            ctx = browser.new_context(viewport={'width':width,'height':1000},locale='ru-RU')
            page = ctx.new_page()
            page.set_default_timeout(4000)
            errors,requests = [],[]
            page.on('pageerror',lambda error: errors.append(str(error)))
            def route(r):
                u=urlsplit(r.request.url)
                if u.scheme=='file':
                    return r.continue_()
                if u.hostname=='docs.miropencart.ru':
                    requests.append((r.request.url,r.request.headers.get('referer')))
                    r.fulfill(body='guide')
                elif u.path=='/':
                    r.fulfill(body=html,content_type='text/html;charset=utf-8')
                elif u.path in static:
                    r.fulfill(path=static[u.path])
                else:
                    r.abort()
            ctx.route('**/*',route)
            if bank=='tochka':
                source=Path(work)/'settings.html'
                source.write_text(html)
                page.goto(source.as_uri())
            else:
                page.goto('http://fixture.test/?user_token=must-not-leak')
            page.locator('#acq-link-connection').focus()
            page.keyboard.press('End')
            tab=page.locator('#acq-link-guide')
            assert tab.get_attribute('aria-selected')=='true' and tab.get_attribute('aria-label')=='Документация'
            pane=page.locator('#tab-guide')
            pane.wait_for(state='visible')
            links=pane.locator('.acq-docs a')
            expected=['https://docs.miropencart.ru/'+bank+'-acquiring/'+s for s in topics.split()]
            assert links.evaluate_all('aa=>aa.map(a=>a.href)')==expected and not requests
            assert links.evaluate_all('aa=>aa.every(a=>a.target==="_blank" && a.relList.contains("noopener") && a.relList.contains("noreferrer") && a.offsetHeight>=44)')
            assert pane.evaluate('e=>e.scrollWidth<=e.clientWidth+1')
            if screens:
                pane.screenshot(path=screens/f'{bank}-{width}.png')
            links.first.focus()
            with page.expect_popup() as popup:
                page.keyboard.press('Enter')
            new=popup.value
            new.wait_for_load_state()
            assert requests==[(expected[0],None)] and new.evaluate('window.opener===null')
            new.close()
            pane.locator('summary').first.focus()
            page.keyboard.press('Enter')
            assert pane.locator('.acq-doc-local').evaluate('d=>d.open')
            assert not errors,errors
            ctx.close()
    browser.close()
    print('Documentation links, privacy, navigation and local guide verified for both modules.')
