"""Build the native OpenCart 4 package from the release's canonical upload tree."""

import json
from pathlib import Path
import re
import runpy
import shutil

PORT = Path(__file__).parent
ROUTE = "extension/tbank/payment/tbank"


def replace_once(text, old, new):
    if text.count(old) != 1:
        raise ValueError(f"Expected a single match for {old[:80]!r}")
    return text.replace(old, new)


def routes(text):
    text = re.sub(r"extension/payment/tbank/([a-zA-Z]+)", ROUTE + r".\1", text)
    return text.replace('extension/payment/tbank', ROUTE).replace('sale/order/info', 'sale/order.info').replace('sale/order/history', 'sale/order.history').replace('account/order/info', 'account/order.info')


def convert_mvc(text, side, layer):
    area = side.capitalize()
    base = layer.capitalize()
    header = f'namespace Opencart\\{area}\\{base}\\Extension\\Tbank\\Payment;\n\nuse TbankApi;\nuse TbankReceiptBuilder;'
    text = replace_once(text, '<?php', '<?php\n' + header)
    text = replace_once(text, f'class {base}ExtensionPaymentTbank extends {base}', f'class Tbank extends \\Opencart\\System\\Engine\\{base}')
    text = routes(text).replace('model_extension_payment_tbank', 'model_extension_tbank_payment_tbank')
    text = text.replace("DIR_SYSTEM . 'library/tbank/", "DIR_EXTENSION . 'tbank/system/library/tbank/")
    text = text.replace("rtrim(str_replace('\\\\', '/', DIR_SYSTEM), '/') . '/library/tbank/", "rtrim(str_replace('\\\\', '/', DIR_EXTENSION), '/') . '/tbank/system/library/tbank/")
    text = text.replace("['payment_code']", "['payment_method']['code']").replace("['payment_method']['code'] ?? '') !== 'tbank'", "['payment_method']['code'] ?? '') !== 'tbank.tbank'")
    text = text.replace("$sessionPayCode !== 'tbank'", "$sessionPayCode !== 'tbank.tbank'")
    text = text.replace('model_checkout_order->addOrderHistory(', 'model_checkout_order->addHistory(').replace('model_sale_order->getOrderProducts(', 'model_sale_order->getProducts(').replace('model_sale_order->getOrderTotals(', 'model_sale_order->getTotals(')
    if layer == 'controller':
        session_token = "'customer_token=' . urlencode((string)($this->session->data['customer_token'] ?? ''))"
        for account_route in ('account/account', 'account/order'):
            text = text.replace("link('" + account_route + "', '', true)", "link('" + account_route + "', " + session_token + ", true)")
        text = text.replace("link('account/order.info', 'order_id='", "link('account/order.info', " + session_token + " . '&order_id='")
        # OpenCart 4 accepts transport options in the constructor, not on the Mail instance.
        pattern = r'(?m)^([ ]*)\$mail = new \\Mail\(\$engine\);\n((?:\1\$mail->\w+\s*= [^\n]+;\n)+)'
        def mail(match):
            indent, props = match.groups()
            opts = re.findall(r'\$mail->(\w+)\s*= ([^\n]+);', props)
            if len(opts) != 6:
                raise ValueError('Unexpected Mail transport arguments')
            lines = [indent + '    ' + repr(key) + ' => ' + value + ',' for key, value in opts]
            return indent + '$mail = new \\Opencart\\System\\Library\\Mail($engine, [\n' + '\n'.join(lines) + '\n' + indent + ']);\n'
        text, changes = re.subn(pattern, mail, text)
        if changes != 1:
            raise ValueError(f'Unexpected Mail construction in {side}')
    if layer == 'model':
        text = text.replace("(string)$cached === self::DB_SCHEMA_VERSION", "$cached === self::DB_SCHEMA_VERSION")
        # 4.0 supports vouchers. The 4.1 core removed the order_voucher table.
        entry = '    public function getOrderVouchers(int $orderId): array\n    {\n'
        check = '''        if (version_compare(VERSION, '4.1.0.0', '>=')) {
            return [];
        }
'''
        text = replace_once(text, entry, entry + check)
    if side == 'catalog' and layer == 'controller':
        text = replace_once(text, '$affiliateAuto && ((!$wasIn && $willBeIn) || (!$wasComplete && $willBeComplete))', '$affiliateAuto && !$wasComplete && $willBeComplete')
        text = replace_once(text, '$shouldReverseAff = ($wasIn && !$willBeIn);', '$shouldReverseAff = $wasComplete && !$willBeComplete;')
        # OpenCart 4 dispatches totals through extension-specific model proxies.
        original = """                        $this->load->model('extension/total/' . $code);
                        $prop     = 'model_extension_total_' . $code;
                        $totModel = $this->registry->get($prop);"""
        if text.count(original) != 2:
            raise ValueError('Missing checkout total recovery handlers')
        text = text.replace(original, """                        $this->load->model('extension/' . $ot['extension'] . '/total/' . $code);
                        $totModel = $this->{'model_extension_' . $ot['extension'] . '_total_' . $code};""")
        for action in ('confirm', 'unconfirm'):
            start = text.index('                        if (is_object($totModel)', text.index("$totModel = $this->{'model_extension_'"))
            end = text.index(' {', start)
            if action not in text[start:end]:
                raise ValueError(f'Missing checkout total proxy callback {action}')
            text = text[:start] + f'                        if (isset($totModel->{action}))' + text[end:]
        text = replace_once(text, '$totModel->unconfirm($orderId);', "$totModel->unconfirm(version_compare(VERSION, '4.1.0.0', '>=') ? $orderInfo : $orderId);")
        start = text.index('                    $credited = false;')
        end = text.index('\n                }', start)
        text = text[:start] + """                    $description = 'Order ID: #' . $orderId;
                    if (version_compare(VERSION, '4.1.0.0', '>=')) {
                        $this->load->model('account/transaction');
                        $this->model_account_transaction->addTransaction($affiliateId, $orderId, $description, $commission);
                    } else {
                        $this->load->model('account/customer');
                        $this->model_account_customer->addTransaction($affiliateId, $description, $commission, $orderId);
                    }""" + text[end:]
        text = text.replace('$this->model_checkout_order->addHistory(', '$this->addCheckoutHistory(')
        method = '    private function sendJson(array $payload): void'
        text = replace_once(text, method, (PORT / 'order_history.php.inc').read_text() + '\n' + method)
    if side == 'catalog' and layer == 'model':
        entry = '    public function getMethod($address, $total): array'
        text = replace_once(text, entry, (PORT / 'get_methods.php.inc').read_text() + '\n' + entry)
        text = text.replace('if ($status && $geoZoneId > 0)', "if ($status && $geoZoneId > 0 && $this->config->get('config_checkout_payment_address'))")
    if side == 'admin' and layer == 'model':
        text = text.replace('catalog/model/checkout/order/addOrderHistory/after', 'catalog/model/checkout/order.addHistory/after')
        text = text.replace("'trigger' => 'catalog/model/checkout/order.addHistory/after'", "'trigger' => version_compare(VERSION, '4.1.0.0', '>=') ? 'catalog/model/checkout/order.addHistory/after' : 'catalog/model/checkout/order/addHistory/after'")
        for method in ('updateOrderStatusSilently', 'getStockReconcileSnapshot'):
            start = text.index('    public function ' + method + '(')
            opening = text.index('{', text.index(')', start)) + len('{\n')
            text = text[:opening] + "        require_once DIR_EXTENSION . 'tbank/system/library/tbank/TbankApi.php';\n" + text[opening:]
        begin = text.index('        try {', text.index('    public function ensureEvents(): void'))
        end = text.index('\n    }', begin)
        text = text[:begin] + '''        $this->load->model('setting/event');
        foreach ($events as $event) {
            $existing = $this->model_setting_event->getEventByCode($event['code']);
            if ($existing && $existing['trigger'] === $event['trigger'] && $existing['action'] === $event['action'] && (int)$existing['status'] === 1) {
                continue;
            }
            $this->model_setting_event->deleteEventByCode($event['code']);
            $this->model_setting_event->addEvent($event + ['description' => 'T-Bank acquiring', 'status' => true, 'sort_order' => 0]);
        }''' + text[end:]
        # Only stock reconciliation needs variant master rows. Receipt product lists stay unchanged.
        text = replace_once(text, 'SELECT `order_product_id`, `product_id`, `quantity` FROM `" . DB_PREFIX . "order_product` WHERE', 'SELECT `order_product_id`, `product_id`, `quantity` FROM " . TbankApi::stockOrderProductsSql(DB_PREFIX, $orderId) . " op WHERE')
        key = '"FROM `" . DB_PREFIX . "order_product` op "'
        text = text.replace(key, '"FROM " . TbankApi::stockOrderProductsSql(DB_PREFIX, $orderId) . " op "', 1)
    return text


def template(text):
    text = text.replace('admin/controller/extension/payment/tbank.php', 'extension/tbank/admin/controller/payment/tbank.php')
    text = routes(text).replace('OpenCart 3', 'OpenCart 4').replace('addOrderHistory/after', 'addHistory')
    text = text.replace(' (или закэширован в <code>storage/modification/</code> / PHP OPcache)', ' (проверьте PHP OPcache)')
    text = text.replace('Перезапишите все файлы из папки <code>upload/</code> свежего архива <code>.ocmod.zip</code> и очистите кэш модификаторов / PHP OPcache.', 'Переустановите свежий <code>tbank.ocmod.zip</code> через установщик расширений и очистите кэш шаблонов и PHP OPcache.')
    text = text.replace('Перезапишите все PHP-файлы из папки upload/ свежего архива, удалите старую копию в storage/modification/ (если есть) и сбросьте кэш модификаторов / PHP OPcache.', 'Переустановите свежий tbank.ocmod.zip через установщик расширений и очистите кэш шаблонов и PHP OPcache.')
    text = text.replace('кэш модификаторов', 'кэш расширений')
    for old, new in [('data-toggle','data-bs-toggle'), ('data-target','data-bs-target'), ('data-dismiss','data-bs-dismiss'), ('pull-right','float-end'), ('pull-left','float-start'), ('btn-default','btn-outline-secondary'), ('text-right','text-end')]:
        text = text.replace(old, new)
    text = re.sub(r'<li( class="active")?><a href="(#tab-[^\"]+)" data-bs-toggle="tab">', lambda m: '<li class="nav-item"><a class="nav-link' + (' active' if m[1] else '') + '" href="' + m[2] + '" data-bs-toggle="tab">', text)
    text = text.replace('li.active a[data-bs-toggle="tab"]', 'a.active[data-bs-toggle="tab"]').replace('li.active > a', 'li > a.active')
    text = re.sub(r'\blabel label-(default|primary|success|danger|info|warning)', lambda m: 'badge bg-' + ('secondary' if m[1]=='default' else m[1]), text)
    return text


def apply(stage: Path):
    stage = Path(stage)
    for side in ('admin', 'catalog'):
        for layer in ('controller', 'model', 'language/en-gb', 'language/ru-ru'):
            source = stage / side / layer / 'extension/payment'
            target = stage / side / layer / 'payment'
            source.rename(target)
            source.parent.rmdir()
            if layer in ('model', 'controller'):
                file = target / 'tbank.php'
                file.write_text(convert_mvc(file.read_text(), side, layer))
        view = stage / side / 'view'
        source = view / ('template/extension/payment' if side == 'admin' else 'theme/default/template/extension/payment')
        target = view / 'template/payment'
        target.parent.mkdir(parents=True, exist_ok=True)
        source.rename(target)
        if side == 'catalog':
            shutil.rmtree(view / 'theme')
        else:
            source.parent.rmdir()
        for file in target.glob('*.twig'):
            text = template(file.read_text())
            if side == 'admin' and file.name == 'tbank.twig':
                text = text.replace('</style>', (PORT / 'admin.css').read_text() + '</style>', 1)
            file.write_text(text)
    library = stage / 'system/library/tbank'
    api = library / 'TbankApi.php'
    text = api.read_text()
    text = replace_once(text, '$affiliateAuto && !$forceUnconfirm && ((!$wasIn && $willBeIn) || (!$wasComplete && $willBeComplete))', '$affiliateAuto && !$forceUnconfirm && !$wasComplete && $willBeComplete')
    text = replace_once(text, '$shouldReverseAff = ($wasIn && !$willBeIn) || ($forceUnconfirm && !$willBeIn);', '$shouldReverseAff = ($wasComplete || $forceUnconfirm) && !$willBeComplete;')
    marker = '    public static function buildNativeTransitionSnapshot('
    text = replace_once(text, marker, (PORT / 'stock_rows.php.inc').read_text() + '\n' + marker)
    text = text.replace('"FROM `" . $escPrefix . "order_product` op "', '"FROM " . self::stockOrderProductsSql($escPrefix, $orderId) . " op "')
    text = replace_once(text, 'SELECT `order_product_id`, `product_id`, `quantity` FROM `" . $escPrefix . "order_product` ', 'SELECT `order_product_id`, `product_id`, `quantity` FROM " . self::stockOrderProductsSql($escPrefix, $orderId) . " op ')
    start = text.index('    /**\n     * Resolve writable directory for Mincifry CA bundle')
    end = text.index('    public static function getMincifryBundlePath()', start)
    text = text[:start] + r'''    /** Keep generated files outside the extension directory managed by the native installer. */
    public static function getWritableCertDir(): string
    {
        $path = rtrim(DIR_STORAGE, '/\\') . '/tbank_certs';
        if (!is_dir($path)) {
            @mkdir($path, 0755, true);
        }
        return $path;
    }

''' + text[end:]
    start = text.index('    public static function getCertStatusPath()')
    end = text.index('    public static function getCertLockPath()', start)
    text = text[:start] + '''    public static function getCertStatusPath(): string
    {
        return self::getWritableCertDir() . '/.cert_status.json';
    }

''' + text[end:]
    api.write_text(text)
    cert_cli = library / 'certs/update_mincifry_certs.php'
    cert_text = replace_once(cert_cli.read_text(), "require_once dirname(__DIR__) . '/TbankApi.php';",
                             "require_once dirname(__DIR__, 6) . '/config.php';\nrequire_once dirname(__DIR__) . '/TbankApi.php';")
    cert_cli.write_text(cert_text.replace('php system/library/', 'php extension/tbank/system/library/'))
    cert_readme = library / 'certs/README_CERTS.md'
    cert_readme.write_text(cert_readme.read_text().replace('php system/library/', 'php extension/tbank/system/library/')
                           + '\nСертификаты и служебные файлы этой версии сохраняются в `DIR_STORAGE/tbank_certs/`.\n')

    cron = library / 'cron_sync.php'
    cron.write_text(cron.read_text().replace("$configCandidates[] = dirname(__DIR__, 3)", "$configCandidates[] = dirname(__DIR__, 5) . '/config.php';\n$configCandidates[] = dirname(__DIR__, 3)"))
    version = re.search(r"DB_SCHEMA_VERSION = '([^']+)'", (stage/'admin/model/payment/tbank.php').read_text()).group(1)
    manifest = dict(name='Т-Банк Эквайринг', description='Оплата банковскими картами и СБП через Т-Банк', version=version, author='Varyag Nord', link='https://github.com/varyagnord/tbank-opencart')
    (stage / 'install.json').write_text(json.dumps(manifest, ensure_ascii=False, indent=2) + '\n')
    runpy.run_path(str(PORT / 'early.py'))['apply'](stage)
