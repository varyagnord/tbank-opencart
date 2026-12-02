"""Runtime compatibility for OpenCart 4.0.0.x and 4.0.1.x in the native 4.x ZIP."""

from pathlib import Path
import re
import shutil


def apply(stage: Path):
    stage = Path(stage)
    support = 'TbankPlatform4'
    shutil.copyfile(Path(__file__).with_name('early_platform.php.inc'),
                    stage / 'system/library/tbank/TbankPlatform4.php')
    route_literal = re.compile(r"'(/index\.php\?route=)?((?:extension/tbank/payment/tbank|account/order|sale/order)\.[a-zA-Z]+)(&[^']*)?'")

    def adapt_route(match):
        prefix, route, query = match.groups()
        parts = [repr(prefix)] if prefix else []
        parts.append(f"{support}::route('{route}')")
        if query:
            parts.append(repr(query))
        return ' . '.join(parts)

    for side in ('admin', 'catalog'):
        for layer in ('controller', 'model'):
            path = stage / side / layer / 'payment/tbank.php'
            text = path.read_text().replace('use TbankApi;', """use TbankApi;
use TbankPlatform4;

require_once DIR_EXTENSION . 'tbank/system/library/tbank/TbankPlatform4.php';""")
            text = route_literal.sub(adapt_route, text)
            for variable in ('$orderInfo', '$orderExists', '$orderInfoForStore'):
                text = text.replace(f"({variable}['payment_method']['code'] ?? '')", f"{support}::orderPaymentCode({variable})")
            text = text.replace("!== 'tbank.tbank'", f'!== {support}::paymentCode()')
            text = text.replace("(string)($this->session->data['payment_method']['code'] ?? '')",
                                f"{support}::selectedCode($this->session->data['payment_method'] ?? '')")
            text = text.replace(r'new \Opencart\System\Library\Mail($engine, [', f'{support}::mail($engine, [')
            if side == 'catalog' and layer == 'model':
                start = text.index("        if (!$this->config->get('payment_tbank_status')", text.index('public function getMethods('))
                end = text.index('        if (!$method)', start)
                block = text[start:end]
                totals = block[block.index('        $totals ='):block.index('        $method =')]
                text = text[:start] + '        $method = $this->getMethod($address);\n' + text[end:]
                entry = 'public function getMethod($address, $total): array\n    {'
                text = text.replace(entry, 'public function getMethod($address, $total = null): array\n    {\n'
                                    + block[:block.index('        $totals =')] + '        if ($total === null) {\n'
                                    + ''.join('    ' + line for line in totals.splitlines(keepends=True)) + '        }')
                text = text.replace("$geoZoneId > 0 && $this->config->get('config_checkout_payment_address')",
                                    "$geoZoneId > 0 && (TbankPlatform4::usesFlatMethods() || $this->config->get('config_checkout_payment_address'))")
                shipping = """$curShipCode = !empty($this->session->data['shipping_method']['code'])
                    ? strtolower(trim((string)$this->session->data['shipping_method']['code']))
                    : '';"""
                if text.count(shipping) != 1:
                    raise ValueError('Missing checkout shipping code restriction')
                text = text.replace(shipping, "$curShipCode = strtolower(trim(TbankPlatform4::selectedCode($this->session->data['shipping_method'] ?? '')));")
            if side == 'admin' and layer == 'model':
                call = "            $this->model_setting_event->addEvent($event + ['description' => 'T-Bank acquiring', 'status' => true, 'sort_order' => 0]);"
                if text.count(call) != 1:
                    raise ValueError('Missing native event registration')
                text = text.replace(call, """            if (version_compare(VERSION, '4.0.1.0', '<')) {
                $this->model_setting_event->addEvent($event['code'], 'T-Bank acquiring', $event['trigger'], $event['action'], true, 0);
            } else {
    """ + call + '\n            }')
            path.write_text(text)
