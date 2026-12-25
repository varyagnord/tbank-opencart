"""Generate the OpenCart/ocStore 2.1 payment package from the common implementation."""
from pathlib import Path
import shutil

HERE = Path(__file__).parent


def replace_section(text, start, end, replacement):
    left = text.index(start)
    right = text.index(end, left)
    return text[:left] + replacement + text[right:]


def affiliate_ledger(text, end):
    # OC2 keeps partners in a separate ledger from customers' store credit.
    start = text.index('        if ($affiliateId > 0 && $commission > 0)')
    finish = text.index(end, start)
    ledger = text[start:finish].replace('customer_transaction', 'affiliate_transaction')
    ledger = ledger.replace('`customer_id`', '`affiliate_id`')
    if '$credited = false;' in ledger:
        ledger = replace_section(
            ledger, '                    $credited = false;', '                }\n            } elseif',
            """                    $this->load->model('affiliate/affiliate');
                    $this->model_affiliate_affiliate->addTransaction($affiliateId, $commission, $orderId);
""",
        )
    return text[:start] + ledger + text[finish:]


def admin_model(text):
    return replace_section(
        text, '    /**\n     * Self-healing registration', '    public function hasLegacyOcmod()',
        (HERE / 'events.inc.php').read_text() + '\n' + '\n',
    )


def admin_controller(text):
    text = replace_section(text, '    /**\n     * OpenCart 2.1 Native Event Handler: admin/view/', '    /**\n     * Renders T-Bank panel', """    // OpenCart 2.1 sale/order/info asks each payment controller for its order tab.
    public function order()
    {
        $orderId = (int)($this->request->get['order_id'] ?? 0);
        if (!$orderId) {
            return '';
        }
        $this->load->model('sale/order');
        $order = $this->model_sale_order->getOrder($orderId);
        if (!$order || $order['payment_code'] !== 'tbank' || !$this->getStoreSettingValue((int)$order['store_id'], 'tbank_status', false)) {
            return '';
        }
        return $this->orderTab(['order_id' => $orderId]);
    }

    public function onLayoutChanged($id)
    {
        if (is_numeric($id)) {
            $this->load->model('payment/tbank');
            $this->model_payment_tbank->ensureAccountLayouts();
        }
    }

""")
    for template in ('tbank', 'tbank_order_tab'):
        text = text.replace("view('payment/" + template + "'", "view('payment/" + template + ".tpl'")
    return text


def storefront(text):
    # Native 2.1 history events receive the persisted order ID as a scalar.
    text = replace_section(text, '    public function onOrderHistoryAfter(', '        if (!empty(self::$closingReceiptInProgress', """    public function onOrderHistoryAfter($id)
    {
        if (!is_numeric($id) || (int)$id <= 0) {
            return;
        }
        $orderId = (int)$id;
""")
    history = text.index('    public function onOrderHistoryAfter')
    where = text.index("            $orderStoreId", history)
    text = text[:where] + "            $orderStatusId = (int)$orderInfo['order_status_id'];\n" + text[where:]
    text = replace_section(text, '    public function onAccountMenuAfter', '    /**\n     * Customer Account page', """    public function accountBlock()
    {
        if (!$this->customer->isLogged() || !$this->config->get('tbank_status')) {
            return '';
        }
        $route = (string)($this->request->get['route'] ?? '');
        if ($route === 'account/account' && $this->cfgBool('tbank_enable_saved_cards', false)) {
            $url = htmlspecialchars($this->url->link('payment/tbank/cards', '', true), ENT_QUOTES, 'UTF-8');
            return '<ul class="list-unstyled"><li class="tbank-account-cards-item"><a href="' . $url . '">Мои сохранённые карты (Т-Банк)</a></li></ul>';
        }
        if ($route === 'account/order/info') {
            return $this->accountRepayBanner();
        }
        return '';
    }

""")
    original_method = text.index('    public function onAccountOrderInfoAfter')
    rules_start = text.index('        $flowMode', original_method)
    rules_end = text.index('            // Anchor 1:', rules_start)
    next_method = text.index('    /**', rules_end)
    # Account layout modules can also run on the 404 view for another customer's order.
    # Require the authenticated owner's order and the matching storefront explicitly.
    banner = text[rules_start:rules_end].replace('return;', "return '';")
    banner = banner.replace("($data['order_id'] ?? ($this->request->get['order_id'] ?? 0))", "($this->request->get['order_id'] ?? 0)")
    banner = banner.replace("if (!$orderInfo ||", """if (!$orderInfo || (int)$orderInfo['customer_id'] !== (int)$this->customer->getId()
                || (int)$orderInfo['store_id'] !== (int)$this->config->get('config_store_id')
                || (int)$orderInfo['order_status_id'] <= 0 ||""")
    text = text[:original_method] + '    private function accountRepayBanner()\n    {\n' + banner + """            return $banner;
        } catch (\\Throwable $e) {
            return '';
        }
    }

""" + text[next_method:]
    text = text.replace("view('payment/tbank', $data)", "view($this->templatePath('tbank'), $data)")
    text = text.replace("view('payment/tbank_cards', $data)", "view($this->templatePath('tbank_cards'), $data)")
    helper = """    private function templatePath($name)
    {
        $suffix = '/template/payment/' . $name . '.tpl';
        $candidate = basename((string)$this->config->get('config_template')) . $suffix;
        return is_file(DIR_TEMPLATE . $candidate) ? $candidate : 'default' . $suffix;
    }

"""
    text = text.replace('    private function sendJson(', helper + '    private function sendJson(')
    return affiliate_ledger(text, '    private function syncOpenCartOrderStatus')


def apply(stage: Path):
    root = stage / 'upload'
    for source in root.rglob('*.twig'):
        if not source.with_suffix('.tpl').is_file():
            raise ValueError(f'Generate the OpenCart 2.1 TPL before applying this port: {source}')
        source.unlink()
    for source in sorted(root.rglob('*')):
        if not source.is_file():
            continue
        relative = source.relative_to(root).as_posix()
        if source.suffix in ('.php', '.tpl', '.md'):
            text = source.read_text()
            replacements = {
                'payment_tbank': 'tbank',
                'model_extension_tbank': 'model_payment_tbank',
                'extension/payment/tbank': 'payment/tbank',
                'ExtensionPaymentTbank': 'PaymentTbank',
                'user_token': 'token',
                'marketplace/extension': 'extension/payment',
                " . '&type=payment'": '',
                'config_mail_engine': 'config_mail_protocol',
                r'new \Mail($engine)': r'new \Mail(["protocol" => $engine])',
                "'extension/total/'": "'total/'",
                "'model_extension_total_'": "'model_total_'",
                'catalog/model/checkout/order/addOrderHistory/after': 'post.order.history.add',
                'OpenCart 3.0.x': 'OpenCart 2.1.x',
                'OpenCart 3': 'OpenCart 2.1',
            }
            for before, after in replacements.items():
                text = text.replace(before, after)
            if relative == 'admin/model/extension/payment/tbank.php':
                text = admin_model(text)
            elif relative == 'admin/controller/extension/payment/tbank.php':
                text = admin_controller(text)
            elif relative == 'catalog/controller/extension/payment/tbank.php':
                text = storefront(text)
            elif source.name == 'TbankOrderSync.php':
                text = affiliate_ledger(text, '        return [')
            elif source.name == 'TbankApi.php':
                # 2.1 defines DIR_SYSTEM, while later OpenCart releases define DIR_STORAGE.
                text = text.replace("defined('DIR_STORAGE') && realpath(DIR_STORAGE)", "realpath(self::storagePath())")
                text = text.replace("defined('DIR_STORAGE') && DIR_STORAGE !== ''", "self::storagePath() !== ''")
                text = text.replace('realpath(DIR_STORAGE)', 'realpath(self::storagePath())')
                text = text.replace('(string)DIR_STORAGE', 'self::storagePath()')
                text = text.replace('    public static function validateCustomPemPath(', '''    private static function storagePath()
    {
        return defined('DIR_STORAGE') ? DIR_STORAGE : (defined('DIR_SYSTEM') ? DIR_SYSTEM . 'storage/' : '');
    }

    public static function validateCustomPemPath(''')
            source.write_text(text)
        target = root / relative.replace('/extension/payment/', '/payment/').replace('/language/en-gb/', '/language/english/').replace('/language/ru-ru/', '/language/russian/')
        if target != source:
            target.parent.mkdir(parents=True, exist_ok=True)
            source.rename(target)
    controller = root / 'catalog/controller/module/tbank.php'
    controller.parent.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(HERE / 'account.php', controller)
    for folder in sorted((path for path in root.rglob('*') if path.is_dir()), reverse=True):
        if not any(folder.iterdir()):
            folder.rmdir()
