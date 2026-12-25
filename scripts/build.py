#!/usr/bin/env python3
"""Build an isolated OpenCart acquiring extension using a trusted product manifest."""
import argparse
import hashlib
import json
import importlib.util
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[1]
TOOLS = ROOT / 'scripts'
PORTS = ('oc21', 'oc23', 'oc4')
PRODUCTS = json.loads((TOOLS / 'products.json').read_text())


def load_driver(product):
    file = ROOT / product['ports'] / 'build.py'
    spec = importlib.util.spec_from_file_location(product['namespace'] + '_installer', file)
    driver = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(driver)
    return driver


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


def build(port, output, twig, provider='tbank'):
    product = PRODUCTS[provider]
    driver = load_driver(product)
    version = driver.package_version()
    filename = product['archives'][port].format(version=version)
    with tempfile.TemporaryDirectory(prefix=provider + '-installer-') as name:
        stage = Path(name)
        upload = stage if port == 'oc4' else stage / 'upload'
        shutil.copytree(ROOT / product['source'], upload, dirs_exist_ok=True)
        shared = ROOT / 'upload/system/library/tbank/Core'
        target = upload / product['library'] / 'Core'
        if (ROOT / product['source'] / product['library'] / 'Core').resolve() != shared.resolve():
            # A second product receives the same shared source, never a copy of the T-Bank adapter.
            shutil.copytree(shared, target)
        library = upload / product['library']
        if not (library / product['bootstrap']).is_file():
            raise ValueError(f'Missing provider bootstrap for {provider}')
        subprocess.run(['php', str(TOOLS / 'assemble.php'), str(upload), product['namespace']], check=True)
        driver.compile_product(port, stage, upload, twig, product)
        required = [library / product['bootstrap'], library / 'Core/Provider.php']
        if not all(path.is_file() for path in required):
            raise ValueError(f'{provider} lost required files after platform compilation')
        package = output / filename
        make_zip(stage, package)
        print(hashlib.sha256(package.read_bytes()).hexdigest(), package)
        return package


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--provider', choices=sorted(PRODUCTS), default='tbank')
    parser.add_argument('--port', choices=PORTS, action='append')
    parser.add_argument('--output', type=Path, default=ROOT / 'dist')
    parser.add_argument('--twig-autoload', default=os.environ.get('OC3_TWIG_AUTOLOAD'))
    args = parser.parse_args()
    for port in args.port or PORTS:
        build(port, args.output, args.twig_autoload, args.provider)
