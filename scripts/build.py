#!/usr/bin/env python3
"""Build the three T-Bank installers from the shared OpenCart implementation."""
import argparse
import hashlib
import importlib.util
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[1]
TOOLS = ROOT / 'scripts'
PORTS = ('oc21', 'oc23', 'oc4')


def package_version():
    model = ROOT / 'upload/admin/model/extension/payment/tbank.php'
    return re.search(r"DB_SCHEMA_VERSION = '([\d.]+)'", model.read_text()).group(1)


def apply_port(port, stage):
    spec = importlib.util.spec_from_file_location('tbank_' + port, ROOT / 'ports' / port / 'build.py')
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


def make_zip(stage, target):
    target.parent.mkdir(parents=True, exist_ok=True)
    with tempfile.NamedTemporaryFile(dir=target.parent, suffix='.zip', delete=False) as tmp:
        pending = Path(tmp.name)
    try:
        with zipfile.ZipFile(pending, 'w') as archive:
            for file in sorted(stage.rglob('*')):
                if not file.is_file():
                    continue
                path = file.relative_to(stage).as_posix()
                entry = zipfile.ZipInfo(path, (2020, 1, 1, 0, 0, 0))
                entry.create_system = 3
                entry.external_attr = 0o100644 << 16
                archive.writestr(entry, file.read_bytes(), compress_type=zipfile.ZIP_DEFLATED, compresslevel=9)
        with zipfile.ZipFile(pending) as archive:
            if archive.testzip() is not None:
                raise RuntimeError(f'Corrupt archive {target.name}')
        pending.chmod(0o644)
        pending.replace(target)
    finally:
        pending.unlink(missing_ok=True)


def build(port, output, twig):
    version = package_version()
    filenames = {'oc21': f'tbank_opencart21_v{version}.ocmod.zip',
                 'oc23': f'tbank_opencart23-3x_v{version}.ocmod.zip',
                 'oc4': 'tbank.ocmod.zip'}
    with tempfile.TemporaryDirectory(prefix='tbank-installer-') as name:
        stage = Path(name)
        upload = stage if port == 'oc4' else stage / 'upload'
        shutil.copytree(ROOT / 'upload', upload, dirs_exist_ok=True)
        if port != 'oc4':
            if not twig or not Path(twig).is_file():
                raise SystemExit('Pass --twig-autoload pointing to OpenCart 3.0.3.8 system/storage/vendor/autoload.php')
            if not (TOOLS / 'vendor/autoload.php').is_file():
                raise SystemExit('Install the build dependency with composer install --working-dir=scripts')
            shutil.copyfile(TOOLS / 'legacy/TemplateValue.php', upload / 'system/library/tbank/TemplateValue.php')
            subprocess.run(['php','-d','error_reporting=22527',str(TOOLS / 'legacy/template.php'),str(twig),
                            *map(str, sorted(upload.rglob('*.twig')))], check=True)
        apply_port(port, stage)
        if port != 'oc4':
            shutil.copyfile(TOOLS / 'legacy/LegacyPhp.php', upload / 'system/library/tbank/LegacyPhp.php')
            subprocess.run(['php', str(TOOLS / 'legacy/php56.php'), str(upload)], check=True)
        validate_layout(port, stage)
        package = output / filenames[port]
        make_zip(stage, package)
        print(hashlib.sha256(package.read_bytes()).hexdigest(), package)
        return package


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--port', choices=PORTS, action='append')
    parser.add_argument('--output', type=Path, default=ROOT / 'dist')
    parser.add_argument('--twig-autoload', default=os.environ.get('OC3_TWIG_AUTOLOAD'))
    args = parser.parse_args()
    for port in args.port or PORTS:
        build(port, args.output, args.twig_autoload)
