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
    html = Path(work)/'access.html'
    html.write_bytes(subprocess.check_output(['php','tests/payment-panel.php',work+'/upload/system/library/tochka']))
    for width in [1280,390,320]:
        p=browser.new_page(viewport={'width':width,'height':1050},locale='ru-RU',device_scale_factor=1.5)
        p.set_default_timeout(3500)
        p.on('pageerror',lambda e: errors.append(str(e)))
        p.goto(html.as_uri())
        p.locator('#acq-link-connection').click()
        p.evaluate('document.activeElement.blur()')
        p.mouse.move(1,1)
        p.evaluate('document.fonts.ready')
        assert p.locator('input[name=api_key]').get_attribute('type')=='password'
        assert p.evaluate('document.body.scrollWidth')<=width
        def shot(name):
            if screens:
                p.locator('.acq-page').screenshot(path=str(screens/f'{name}-{width}.png'))
        shot('connection')
        p.locator('button[data-help-id=api_key]').click()
        tip=p.locator('#tochka-help-portal.is-open')
        assert 'Интеграции и API' in tip.inner_text()
        if screens and width==1280: p.locator('.acq-page').screenshot(path=str(screens/'hint.png'))
        p.keyboard.press('Escape')
        p.locator('button[value=discover]').click()
        assert p.evaluate("document.activeElement.name")=='api_key'
        assert p.locator('[name$=_client_code]').is_hidden()
        assert p.locator('[name$=_retailer]').is_hidden()
        assert not p.locator('.acq-save [data-help-id]').count()
        p.evaluate("""() => {window.calls=[];window.jQuery.ajax = o=>{
            calls.push(o.data.command);
            if(o.data.api_key!=='demo.fake.key' || o.data.command!=='discover')throw Error('lookup');
            return jQuery.Deferred().resolve({client:'123456789',items:{'123456789012345':'Демо-магазин · 123456789012345'}})
        }}""")
        p.fill('[name=api_key]','demo.fake.key')
        p.wait_for_selector('.acq-discovery[data-state=ok]')
        client=p.locator('[name$=_client_code]')
        outlet=p.locator('[name$=_retailer]')
        assert client.is_hidden() and outlet.is_hidden()
        assert p.evaluate("calls")==['discover']
        assert p.evaluate("new FormData(document.querySelector('input[name=api_key]').form).get('payment_tochka_retailer')")=='123456789012345'
        assert client.input_value()=='123456789'
        shot('found')
        assert 'demo.fake.key' not in p.content()
        p.evaluate("""() => {window.jQuery.ajax = o=>{
            const id=o.data.payment_tochka_client_code;
            return jQuery.Deferred().resolve(id==='123456789' ?
              {items:{'123456789012345':'A'}} : id==='987654321' ?
              {items:{'123456789012346':'B1','123456789012347':'B2'}} : {companies:{'123456789':'ООО «Демо-магазин» · 123456789','987654321':'ООО «Пример» · 987654321'}})
        }}""")
        p.fill('[name=api_key]','second.fake.key')
        assert outlet.input_value()==''
        client.wait_for(state='visible')
        assert outlet.is_hidden()
        shot('companies')
        client.select_option('123456789')
        assert outlet.input_value()=='123456789012345' and outlet.is_hidden()
        client.select_option('987654321')
        assert outlet.input_value()=='' and outlet.is_visible()
        shot('outlets')
        outlet.select_option('123456789012347')
        assert 'Применить' in p.locator('.acq-discovery').inner_text()
        p.evaluate("""() => {window.jQuery.ajax=o=>jQuery.Deferred().resolve({client:'987654321',
            items:{'123456789012346':'Магазин на Невском','123456789012347':'Интернет-магазин'}})}""")
        p.fill('[name=api_key]','single.fake.key')
        outlet.wait_for(state='visible')
        assert client.is_hidden() and client.input_value()=='987654321' and not outlet.input_value()
        shot('choice')
        p.evaluate("""() => {window.jQuery.ajax=o=>jQuery.Deferred().reject()}""")
        p.fill('[name=api_key]','offline.fake.key')
        p.wait_for_selector('.acq-discovery[data-state=error]')
        assert client.input_value()==outlet.input_value()==''
        assert p.locator('button[value=discover]').is_enabled()
        p.evaluate("""() => { window.jQuery.ajax=o=>window.late=jQuery.Deferred() }""")
        p.fill('[name=api_key]','stale.fake.key')
        p.wait_for_function('!!window.late')
        p.fill('[name=api_key]','')
        p.evaluate("""late.resolve({client:'123456789',items:{'123456789012345':'A'}})""")
        assert client.input_value()==outlet.input_value()==''
        p.evaluate("""() => {window.jQuery.ajax=o=>jQuery.Deferred().resolve(o.data.payment_tochka_client_code ?
            {client:'987654321',items:{'123456789012345':'A'}} : {error:'Введите код клиента'})}""")
        p.fill('[name=api_key]','limited.fake.key')
        client.wait_for(state='visible')
        assert outlet.is_hidden()
        client.fill('987654321')
        p.wait_for_selector('.acq-discovery[data-state=ok]')
        assert outlet.input_value()=='123456789012345'
        assert p.evaluate('document.documentElement.scrollWidth')<=width
        p.evaluate("""() => {window.requests=[];document.addEventListener('submit',e=>{
            if(!e.defaultPrevented)requests.push(e.submitter.value);
            e.preventDefault();
        })}""")
        for action in ['apply','save']:
            p.locator('.acq-save button[value='+action+']').click()
            assert p.locator('.acq-pending').count()==1
            p.wait_for_timeout(40)
            p.evaluate("window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true}))")
        assert p.evaluate('requests')==['apply','save'],(p.evaluate('requests'),errors)
        p.close()
    html.write_bytes(subprocess.check_output(['php','tests/payment-panel.php',work+'/upload/system/library/tochka'],
                                             env=dict(os.environ,ACQ_TEST_ISSUES='yes')))
    for width in [1280,320]:
        p=browser.new_page(viewport={'width':width,'height':940})
        p.on('pageerror',lambda e: errors.append(str(e)))
        p.set_default_timeout(3000)
        p.goto(html.as_uri())
        p.locator('#acq-link-connection').click()
        links=p.locator('[data-focus-field]')
        assert links.count()==5
        for link in links.all():
            link.click()
            assert p.evaluate('document.activeElement.name')==link.get_attribute('data-focus-field')
        assert p.evaluate('document.body.scrollWidth')<=width
        # The OC3 legacy handler must never intercept native toolbar submits.
        p.evaluate("""() => {
            window.intercepted=false;
            jQuery('button[type=submit]').on('click',()=>{window.intercepted=true});
            document.addEventListener('submit',e=>{window.cmd=new FormData(e.target,e.submitter).get('command');e.preventDefault()});
        }""")
        p.click('.acq-save button[value=apply]')
        assert p.evaluate('!intercepted && cmd==="apply"')
        p.close()
    assert not errors,errors
    browser.close()
