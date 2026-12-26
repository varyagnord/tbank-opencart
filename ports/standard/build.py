"""Platform bindings for standalone payment extensions. Product code is trusted build metadata."""
from pathlib import Path
import json
import re
import subprocess

HERE = Path(__file__).resolve().parent
TOOLS = HERE.parents[1] / 'scripts'


def prepare(port, stage, upload, code, product):
    modern = port == 'oc4'
    ns = product['namespace']
    route = f'extension/{code}/payment/{code}' if modern else ('payment/' if port == 'oc21' else 'extension/payment/') + code
    native = 'payment/' + code if modern else route
    library = f"DIR_EXTENSION . '{code}/system/library/{code}'" if modern else f"DIR_SYSTEM . 'library/{code}'"
    if product['library'] != 'system/library/' + code or ns != code.capitalize():
        raise ValueError('Standard products use their OpenCart code for PHP and library identity')

    sku = product['activation_sku']
    if not re.fullmatch(r'[0-9]+(?:[.][0-9]+)+',product['version']):
        raise ValueError('Invalid product version')

    def emit(target, template, **params):
        custom = HERE.parents[1] / 'providers' / code / 'opencart' / (template + '.php.in')
        source = custom if custom.is_file() else HERE / 'templates' / (template + '.php.in')
        text = source.read_text()
        for key, value in dict(code=code, activation=sku or "", version=product["version"], route=route, library=library, **params).items():
            text = text.replace('@' + key + '@', value)
        if re.search(r'@[a-z]+@', text):
            raise ValueError('Unknown platform binding')
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(text)

    emit(upload / product['library'] / 'Module.php', 'Module')
    for area, layer, template in [('admin','controller','admin'), ('catalog','controller','catalog'), ('catalog','model','model')]:
        kind = layer.capitalize()
        namespace = f'namespace Opencart\\{area.capitalize()}\\{kind}\\Extension\\{ns}\\Payment;' if modern else ''
        base = f'\\Opencart\\System\\Engine\\{kind}' if modern else kind
        name = ns if modern else kind + ''.join(part.capitalize() for part in route.split('/'))
        emit(upload / area / layer / (native+'.php'), template, namespace=namespace, base=base, **{'class':name})
    title = product['name'].replace('\\','\\\\').replace("'", "\\'")
    for area in ('admin','catalog'):
        for locale in ('ru-ru','en-gb','russian','english'):
            target = upload / area / 'language' / locale / (native+'.php')
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_text("<?php\n$_['heading_title'] = $_['text_title'] = '"+title+"';\n$_['text_"+code+"'] = $_['heading_title'];\n")
    if modern:
        (stage/'install.json').write_text(json.dumps(dict(name=product['name'],version=product['version'],
            author='OpenCarter', link='https://opencarter.ru/'),ensure_ascii=False))


def compile_product(port, stage, upload, twig, product):
    if port != 'oc4':
        library = upload / product['library']
        code = library.name
        (library / 'LegacyPhp.php').write_text((TOOLS/'legacy/LegacyPhp.php').read_text().replace('TbankLegacyPhp',product['namespace']+'LegacyPhp'))
        subprocess.run(['php',str(TOOLS/'legacy/php56.php'),str(upload),code],check=True)
