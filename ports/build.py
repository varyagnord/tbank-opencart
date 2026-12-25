"""T-Bank compatibility target. Only this driver knows the historic installer layout."""
import importlib.util
from pathlib import Path
import re
import shutil
import subprocess

ROOT = Path(__file__).resolve().parents[1]
TOOLS = ROOT / 'scripts'


def package_version():
    api = ROOT / 'upload/system/library/tbank/TbankApi.php'
    return re.search(r"MODULE_VERSION = '([\d.]+)'", api.read_text()).group(1)


def apply_port(port, stage, product):
    spec = importlib.util.spec_from_file_location('tbank_' + port, ROOT / product['ports'] / port / 'build.py')
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    module.apply(stage)


def validate_layout(port, stage):
    files = {path.relative_to(stage).as_posix() for path in stage.rglob('*') if path.is_file()}
    if port == 'oc4':
        required = {'install.json', 'admin/controller/payment/tbank.php', 'catalog/model/payment/tbank.php'}
        allowed = ('admin/', 'catalog/', 'system/')
    elif port == 'oc23':
        required = {'upload/admin/view/template/extension/payment/tbank.' + ext for ext in ('tpl', 'twig')}
        # Native OC3 marketplace/install validates every destination before moving any files.
        allowed = ('upload/admin/controller/extension/', 'upload/admin/model/extension/',
                   'upload/admin/language/', 'upload/admin/view/template/extension/',
                   'upload/catalog/controller/extension/', 'upload/catalog/model/extension/',
                   'upload/catalog/language/', 'upload/catalog/view/theme/', 'upload/system/library/tbank/')
    else:
        required = {'upload/admin/controller/payment/tbank.php', 'upload/catalog/controller/module/tbank.php',
                    'upload/catalog/view/theme/default/template/payment/tbank.tpl'}
        allowed = ('upload/admin/', 'upload/catalog/', 'upload/system/library/tbank/')
    unexpected = [name for name in files - required if not name.startswith(allowed)]
    if unexpected or not required.issubset(files):
        raise ValueError(f'{port} installer paths: missing {sorted(required - files)}, unexpected {unexpected}')


def prepare(port, stage, upload, code, product):
    subprocess.run(['php', str(TOOLS / 'compose-admin.php'), str(upload/'admin/view/template/extension/payment'),
                    code, product['namespace']], check=True)
    library = upload / product['library']
    shutil.copyfile(ROOT / 'shared/ui/checkout.css', library / 'checkout/checkout.css')
    for unused in ('panel.css', 'preview.js', 'Panel.php'):
        (library / 'Presentation' / unused).unlink()


def compile_product(port, stage, upload, twig, product):
    if port != 'oc4':
        if not twig or not Path(twig).is_file():
            raise SystemExit('Pass --twig-autoload pointing to OpenCart 3.0.3.8 system/storage/vendor/autoload.php')
        if not (TOOLS / 'vendor/autoload.php').is_file():
            raise SystemExit('Install the build dependency with composer install --working-dir=scripts')
        shutil.copyfile(TOOLS / 'legacy/TemplateValue.php', upload / 'system/library/tbank/TemplateValue.php')
        subprocess.run(['php','-d','error_reporting=22527',str(TOOLS / 'legacy/template.php'),str(twig),
                        *map(str, sorted(upload.rglob('*.twig')))], check=True)
        subprocess.run(["php", str(ROOT / "tests/legacy-templates.php"), str(twig), str(upload)], check=True)
    apply_port(port, stage, product)
    if port != 'oc4':
        shutil.copyfile(TOOLS / 'legacy/LegacyPhp.php', upload / 'system/library/tbank/LegacyPhp.php')
        subprocess.run(['php', str(TOOLS / 'legacy/php56.php'), str(upload)], check=True)
    validate_layout(port, stage)
