"""Compare settings, order and payment list against an extracted reference revision."""
from pathlib import Path
from urllib.parse import urlsplit
import os
import subprocess
import sys
from playwright.sync_api import sync_playwright

reference, output = map(Path, sys.argv[1:])
output.mkdir(exist_ok=True, parents=True)
root = Path(os.environ['OC3_ROOT']) / 'catalog/view/javascript'
static = {'/jquery.js': root/'jquery/jquery-2.1.1.min.js',
          '/bootstrap.js': root/'bootstrap/js/bootstrap.min.js',
          '/bootstrap.css': root/'bootstrap/css/bootstrap.min.css'}


def capture(browser, folder, name, view, mode, width):
    data = subprocess.check_output(['php', 'tests/fixtures/closing-receipt-dialog.php', view, mode], cwd=folder)
    page = browser.new_page(viewport={'width': width, 'height': 870})

    def route(request):
        path = urlsplit(request.request.url).path
        if path == '/':
            request.fulfill(body=data, content_type='text/html;charset=utf-8')
        elif path in static:
            request.fulfill(path=static[path])
        else:
            request.fulfill(json={})

    page.route('**/*', route)
    page.goto('http://qa.invalid/')
    if view != 'order':
        tab = 'fiscal' if view == 'settings' else 'transactions'
        page.locator(f'a[href="#tab-{tab}"]').first.click(force=True, timeout=4000)
    page.wait_for_timeout(450)
    img = page.screenshot(path=str(output/f'{name}-{view}-{width}.png'), full_page=True, animations='disabled')
    page.close()
    return img


failed = []
with sync_playwright() as pw:
    browser = pw.chromium.launch(executable_path=os.environ['CHROMIUM_PATH'])
    for view, mode in [('order', 'documents'), ('settings', 'verified'), ('list', 'scan')]:
        for width in [320, 390, 1280]:
            before = capture(browser, reference, 'base', view, mode, width)
            after = capture(browser, '.', 'new', view, mode, width)
            if before != after:
                failed.append((view, width))
            print(view, width, before == after, flush=True)
    browser.close()
if failed:
    raise SystemExit(f'Visual differences: {failed}')
