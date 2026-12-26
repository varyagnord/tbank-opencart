#!/usr/bin/env python3
"""Build an isolated OpenCart acquiring extension using a trusted product manifest."""
import argparse
import hashlib
import json
import importlib.util
import os
import re
from pathlib import Path
import shutil
import subprocess
import tempfile
import zipfile

ROOT = Path(__file__).resolve().parents[1]
TOOLS = ROOT / 'scripts'
PORTS = ('oc21', 'oc23', 'oc4')
PRODUCTS = json.loads((TOOLS / 'products.json').read_text())


def sku_for(code, product):
    sku = product.get('activation', code + '_acquiring')
    if sku is False:
        return ''
    if not isinstance(sku, str) or not re.fullmatch('[a-z][a-z0-9_]{1,63}', sku):
        raise ValueError('Invalid activation SKU')
    return sku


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
    version = product.get('version') or driver.package_version()
    if not re.fullmatch(r'[a-z][a-z0-9_]{1,30}', provider) or not re.fullmatch(r'[A-Z][A-Za-z0-9]+', product['namespace']):
        raise ValueError('Unsafe extension identifier')
    filename = product['archives'][port].format(version=version)
    if Path(filename).name != filename or not filename.endswith('.ocmod.zip'):
        raise ValueError('Unsafe archive name')
    for key in ('library', 'bootstrap'):
        path = Path(product[key])
        if path.is_absolute() or '..' in path.parts:
            raise ValueError('Unsafe product path')
    with tempfile.TemporaryDirectory(prefix=provider + '-installer-') as name:
        stage = Path(name)
        upload = stage if port == 'oc4' else stage / 'upload'
        library = upload / product['library']
        if 'source' in product:
            def ignore_shared(directory, names):
                if Path(directory) == ROOT / product['source'] / product['library']:
                    return ['Core', 'Application', 'Presentation', 'admin-help.js', 'admin-help.css']
                return []
            shutil.copytree(ROOT / product['source'], upload, dirs_exist_ok=True, ignore=ignore_shared)
        else:
            shutil.copytree(ROOT/'providers'/provider, library, ignore=shutil.ignore_patterns('opencart'))
        for folder, target in [('core','Core'),('opencart','Application'),('ui','Presentation')]:
            shutil.copytree(ROOT/'shared'/folder, library/target)
        fiscal = ('FiscalGateway.php', 'Registers.php', 'AdditionalRegisters.php', 'CashboxProfiles.php', 'Credentials.php', 'MarkingCatalog.php', 'MarkingProviders.php', 'PiotMarking.php')
        services = set(product.get('services', []))
        if 'registers' in services:
            services.update(fiscal)
        for component in fiscal + ('OperationJournal.php', 'SubscriptionLedger.php'):
            if component not in services:
                (library/'Application'/component).unlink()
        (library/'Presentation/checkout.css').unlink()
        for asset in (ROOT/'shared/assets').glob('admin-help.*'):
            content = asset.read_text().replace('Tbank', product['namespace']).replace('TBANK', provider.upper()).replace('tbank', provider)
            (library/asset.name).write_text(content)
        if hasattr(driver, 'prepare'):
            driver.prepare(port, stage, upload, provider, dict(product, activation_sku=sku_for(provider,product)))
        if not (library / product['bootstrap']).is_file():
            raise ValueError(f'Missing provider bootstrap for {provider}')
        subprocess.run(['php', str(TOOLS / 'assemble.php'), str(upload), product['namespace']], check=True)
        driver.compile_product(port, stage, upload, twig, product)
        required = [library / product['bootstrap'], library / 'Core/Provider.php']
        if not all(path.is_file() for path in required):
            raise ValueError(f'{provider} lost required files after platform compilation')
        package = output / filename
        make_zip(stage, package)
        return package


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    selection = parser.add_mutually_exclusive_group()
    selection.add_argument('--provider', choices=sorted(PRODUCTS), default='tbank')
    selection.add_argument('--all', action='store_true', help='Build every registered product, including test products')
    parser.add_argument('--port', choices=PORTS, action='append')
    parser.add_argument('--output', type=Path, default=ROOT / 'dist')
    parser.add_argument('--twig-autoload', default=os.environ.get('OC3_TWIG_AUTOLOAD'))
    args = parser.parse_args()
    selected = list(PRODUCTS) if args.all else [args.provider]
    for key in ('namespace','library'):
        identities = [spec[key].lower() for spec in PRODUCTS.values()]
        if len(set(identities)) != len(identities):
            parser.error('Duplicate product ' + key)
    # Validate all products before publishing any package from this batch.
    with tempfile.TemporaryDirectory(prefix='acquiring-batch-') as tmp:
        result = []
        for provider in selected:
            for port in dict.fromkeys(args.port or PORTS):
                archive = build(port, Path(tmp)/provider, args.twig_autoload, provider)
                target = (args.output/provider if args.all else args.output)/archive.name
                if any(target == item[1] for item in result):
                    parser.error('Colliding archive names')
                result.append((archive, target))
        for archive, target in result:
            target.parent.mkdir(parents=True, exist_ok=True)
            with tempfile.NamedTemporaryFile(dir=target.parent, delete=False) as handle:
                staging = Path(handle.name)
                with archive.open('rb') as source:
                    shutil.copyfileobj(source, handle)
            staging.chmod(0o644)
            staging.replace(target)
            print(hashlib.sha256(target.read_bytes()).hexdigest(), target)
