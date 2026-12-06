<?php
/**
 * Admin Controller for T-Bank Acquiring API v2 (OpenCart)
 * Route: extension/payment/tbank
 */

class ControllerExtensionPaymentTbank extends Controller
{
    private $error = [];
    private $storeSettings;

    public function index(): void
    {
        // Built-in AJAX dispatcher via ?route=extension/payment/tbank&tbank_ajax=...
        // Prevents "Страница не найдена!" (sub-route 404) on any OpenCart 3 / ocStore / LiveStore router
        $ajaxAction = (string)($this->request->get['tbank_ajax'] ?? $this->request->post['tbank_ajax'] ?? '');
        if ($ajaxAction !== '') {
            switch ($ajaxAction) {
                case 'ensure_certs':
                    $this->ensureCertificates();
                    return;
                case 'update_certs':
                    $this->updateCertificates();
                    return;
                case 'upload_cert':
                    $this->uploadCertificate();
                    return;
                case 'test_connection':
                    $this->testConnection();
                    return;
                case 'mark_product_search':
                    $this->markProductSearch();
                    return;
                case 'tx_items':
                    $this->transactionItems();
                    return;
                case 'tx_list':
                    $this->transactionList();
                    return;
                case 'tx_action':
                    $this->transactionAction();
                    return;
                case 'order_panel':
                    $this->refreshOrderPanel();
                    return;
                case 'receipt_document':
                    $this->receiptDocumentAction();
                    return;
                case 'send_pay_link':
                    $this->sendPayLink();
                    return;
                case 'preview_receipt':
                    $this->previewReceipt();
                    return;
                case 'create_hold_status':
                    $this->createHoldStatus();
                    return;
                case 'clear_logs':
                    $this->clearLogs();
                    return;
            }
        }

        $this->load->language('extension/payment/tbank');

        $headingTitle = $this->lang('heading_title', 'Т-Банк Эквайринг (API v2 · СБП · T-Pay · ФФД 1.2)');
        $this->document->setTitle($headingTitle);

        $this->load->model('setting/setting');
        $this->load->model('setting/store');
        $this->load->model('extension/payment/tbank');
        $this->load->model('localisation/order_status');
        $this->load->model('localisation/geo_zone');
        $this->load->model('localisation/tax_class');

        // Multi-store selector (store_id = 0 for default storefront, >0 for additional storefronts)
        $defaultStoreUrl = defined('HTTPS_CATALOG') && HTTPS_CATALOG ? HTTPS_CATALOG : HTTP_CATALOG;
        $stores = [
            [
                'store_id' => 0,
                'name'     => html_entity_decode((string)$this->config->get('config_name'), ENT_QUOTES, 'UTF-8') . ' (Основной)',
                'url'      => $defaultStoreUrl,
            ],
        ];
        $validStoreIds = [0 => true];
        $licenseUrls = [0 => $defaultStoreUrl];
        try {
            foreach ($this->model_setting_store->getStores() as $stRow) {
                $stId = (int)($stRow['store_id'] ?? 0);
                if ($stId > 0) {
                    $stSsl = trim((string)($stRow['ssl'] ?? ''));
                    $stUrl = trim((string)($stRow['url'] ?? ''));
                    $stores[] = [
                        'store_id' => $stId,
                        'name'     => html_entity_decode((string)($stRow['name'] ?? ('Магазин #' . $stId)), ENT_QUOTES, 'UTF-8'),
                        'url'      => $stSsl !== '' ? $stSsl : ($stUrl !== '' ? $stUrl : $defaultStoreUrl),
                    ];
                    $validStoreIds[$stId] = true;
                    $licenseUrls[$stId] = $stSsl !== '' ? $stSsl : $stUrl;
                }
            }
        } catch (\Throwable $e) {
            // Keep default store only if store table is unavailable
        }

        $applyInline = ($this->request->server['REQUEST_METHOD'] ?? '') === 'POST'
            && ($this->request->post['apply'] ?? '') === 'inline';
        $requestedStore = $this->request->get['store_id'] ?? $this->request->post['store_id'] ?? '0';
        $validId = is_scalar($requestedStore) && ctype_digit((string)$requestedStore);
        $storeId = $validId ? (int)$requestedStore : 0;
        if (!$validId || !isset($validStoreIds[$storeId])) {
            if ($this->request->server['REQUEST_METHOD'] === 'POST') {
                $this->response->addHeader('HTTP/1.1 400 Bad Request');
                if ($applyInline) {
                    $this->sendJson(['success' => false, 'errors' => ['Магазин не найден. Выберите действующую витрину.']]);
                    return;
                }
                $this->response->addHeader('Content-Type: text/plain; charset=utf-8');
                $this->response->setOutput('Магазин не найден. Откройте настройки заново и выберите действующую витрину.');
                return;
            }
            $storeId = 0;
        }
        $settings = $this->storeSettings();
        $getStoreCfg = function (string $key) use ($storeId) {
            return $this->getStoreSettingValue($storeId, $key);
        };
        $hasStoreCfg = function (string $key) use ($storeId): bool {
            return $this->hasStoreSetting($storeId, $key);
        };

        require_once DIR_SYSTEM . 'library/tbank/TbankActivation.php';
        $licenseDomain = \TbankActivation::domain($licenseUrls[$storeId]);
        $localSettings = $this->model_setting_setting->getSetting('payment_tbank', $storeId);
        $receipt = (string)($localSettings['payment_tbank_activation_receipt'] ?? '');
        $activated = \TbankActivation::validReceipt($receipt, $licenseDomain);
        require_once DIR_SYSTEM . 'library/tbank/TbankMarkingPolicy.php';
        $profileKey = 'payment_tbank_mark_profile';
        $markProfileError = '';
        try {
            $markProfile = \TbankMarkingPolicy::decode($localSettings[$profileKey] ?? '', $storeId);
        } catch (\RuntimeException $error) {
            $markProfile = [];
            $markProfileError = $error->getMessage();
        }
        $registration = \TbankMarkingPolicy::registration($storeId,
            trim((string)($this->request->post['payment_tbank_terminal_key'] ?? $getStoreCfg('payment_tbank_terminal_key'))),
            (string)($this->request->post['payment_tbank_environment'] ?? $getStoreCfg('payment_tbank_environment')));
        $saving = $this->request->server['REQUEST_METHOD'] === 'POST' && $this->validate($storeId);
        if ($saving && isset($this->request->post['mark_config'])) {
            try {
                if (!is_array($this->request->post['mark_config'])) {
                    throw new \RuntimeException('Обновите страницу и повторите сохранение настроек маркировки.');
                }
                $markProfile = \TbankMarkingPolicy::form($this->request->post['mark_config'], $markProfile, $registration);
                \TbankMarkingPolicy::validateCatalog($this->db, $storeId, $markProfile);
                $markProfileError = '';
                $markEncoded = \TbankMarkingPolicy::encode($markProfile, $storeId);
            } catch (\RuntimeException $e) {
                $this->error['warning'] = $e->getMessage();
                $saving = false;
            }
        }
        if ($saving) {
            $input = $this->request->post;
            $terminal = $input['payment_tbank_terminal_key'] ?? $getStoreCfg('payment_tbank_terminal_key');
            $enabled = $input['payment_tbank_status'] ?? $getStoreCfg('payment_tbank_status');
            $test = \TbankActivation::isTest($terminal, $input['payment_tbank_environment'] ?? $getStoreCfg('payment_tbank_environment'),
                (string)$getStoreCfg('payment_tbank_custom_api_url'));
            if ($enabled && !$test && !$activated) {
                require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
                $grant = \TbankActivation::activate($licenseDomain, TbankApi::MODULE_VERSION);
                if (isset($grant['receipt'])) {
                    $receipt = $grant['receipt'];
                    $activated = true;
                } else {
                    $messages = [
                        'domain' => 'Укажите домен выбранной витрины в настройках OpenCart.',
                        'purchase' => 'Покупка для домена %s ещё не найдена. Проверьте домен в заказе на площадке и повторите сохранение.',
                        'inactive' => 'Лицензия на %s неактивна. Обратитесь в поддержку через заказ на площадке.',
                        'openssl' => 'Для проверки активации включите расширение PHP OpenSSL.',
                        'unavailable' => 'Не удалось подтвердить активацию %s. Повторите сохранение через несколько минут.',
                    ];
                    $this->error['warning'] = sprintf($messages[$grant['error']], $licenseDomain);
                    $saving = false;
                }
            }
        }
        if ($saving) {
            try {
                $activeGateway = $settings->gatewayOptions($storeId);
                $replacement = trim((string)($this->request->post['payment_tbank_terminal_key'] ?? $getStoreCfg('payment_tbank_terminal_key')));
                if ($activeGateway && $replacement !== $activeGateway['terminal_key']) {
                    $settings->retainTerminal($storeId, $activeGateway);
                }
                $replacementSecret = $this->submittedTerminalSecret($this->request->post);
                if ($activeGateway && $replacement === $activeGateway['terminal_key'] && $replacementSecret !== ''
                    && !hash_equals($activeGateway['secret_key'], $replacementSecret)) {
                    $settings->retainLegacyLinkKey($storeId, $activeGateway['secret_key']);
                }
                $oldTerminal = trim((string)($this->request->post['tbank_previous_terminal'] ?? ''));
                $oldSecret = $this->submittedTerminalSecret(['payment_tbank_secret_key' => $this->request->post['tbank_previous_secret'] ?? '']);
                if ($oldTerminal !== '' || $oldSecret !== '') {
                    if ($oldTerminal === '' || $oldSecret === '' || $oldTerminal === $replacement
                        || preg_match('/[^a-zA-Z0-9._-]/D', $oldTerminal) || strlen($oldTerminal) > 64) {
                        throw new \RuntimeException('Укажите ключ и пароль прежнего терминала. Для действующего используйте основные поля подключения.');
                    }
                    $oldEnvironment = (string)($this->request->post['tbank_previous_environment'] ?? '');
                    if (!in_array($oldEnvironment, ['production_tinkoff', 'test'], true)) {
                        throw new \RuntimeException('Выберите шлюз прежнего терминала.');
                    }
                    $settings->retainTerminal($storeId, ['terminal_key' => $oldTerminal, 'secret_key' => $oldSecret,
                        'environment' => $oldEnvironment, 'ssl_mode' => $activeGateway['ssl_mode'] ?? '']);
                }
            } catch (\RuntimeException $error) {
                $this->error['warning'] = $error->getMessage();
                $saving = false;
            }
        }
        $activationLabel = $activated ? 'Активировано для ' . $licenseDomain
            : 'Тестовый режим свободный. При включении боевого терминала покупка для ' . ($licenseDomain ?: 'домена витрины') . ' проверится автоматически.';
        if ($saving) {
            $post = $this->request->post;
            unset($post['mark_config'], $post[$profileKey], $post['tbank_previous_terminal'], $post['tbank_previous_secret'], $post['tbank_previous_environment']);
            // Keep the original display/rate mode for transactions saved without a pricing snapshot.
            unset($post['payment_tbank_bank_currency']);
            if (isset($localSettings['payment_tbank_bank_currency'])) {
                $post['payment_tbank_bank_currency'] = $localSettings['payment_tbank_bank_currency'];
            }
            if ($markProfile) {
                $post[$profileKey] = $markEncoded ?? ($localSettings[$profileKey] ?? '');
            }
            // Trust only the signed receipt read from this store or received from Strizh.
            $post['payment_tbank_activation_receipt'] = $receipt;
            $isApplyAction = !empty($post['apply']);
            unset($post['apply'], $post['store_id']);

            // editSetting replaces this store's entire group. Retain omitted local gateway
            // fields while leaving inherited fields linked to the default store.
            if (!isset($post['payment_tbank_environment'], $post['payment_tbank_custom_api_url'])) {
                $local = $this->model_setting_setting->getSetting('payment_tbank', $storeId);
                foreach (['payment_tbank_environment', 'payment_tbank_custom_api_url'] as $key) {
                    if (!isset($post[$key]) && isset($local[$key])) {
                        $post[$key] = $local[$key];
                    }
                }
            }

            $submittedSecret = $this->submittedTerminalSecret($post);
            $postedTerminal = trim((string)($post['payment_tbank_terminal_key'] ?? $getStoreCfg('payment_tbank_terminal_key')));
            $post['payment_tbank_terminal_key'] = $postedTerminal;
            $post['payment_tbank_secret_key'] = $settings->secretForTerminal($storeId, $postedTerminal, $submittedSecret);
            $hasSavedSecret = $post['payment_tbank_secret_key'] !== '';
            // Keep a child that uses the default terminal linked to future password rotations.
            if ($storeId > 0 && $submittedSecret === '' && $settings->inheritsCredentials($storeId)
                && $postedTerminal === (string)$this->getStoreSettingValue(0, 'payment_tbank_terminal_key', '')) {
                unset($post['payment_tbank_terminal_key'], $post['payment_tbank_secret_key']);
            }

            // Ensure cryptographically strong Cron token is always persisted
            $existingCronToken = trim((string)$getStoreCfg('payment_tbank_cron_token'));
            $postedCronToken   = trim((string)($post['payment_tbank_cron_token'] ?? ''));
            if (strlen($postedCronToken) >= 16) {
                $post['payment_tbank_cron_token'] = $postedCronToken;
            } elseif (strlen($existingCronToken) >= 16) {
                $post['payment_tbank_cron_token'] = $existingCronToken;
            } else {
                $post['payment_tbank_cron_token'] = $this->generateSecureToken();
            }

            // Normalize checkboxes so unchecked boxes persist as 0
            $checkboxKeys = [
                'payment_tbank_enable_card',
                'payment_tbank_enable_sbp_qr',
                'payment_tbank_enable_tpay',
                'payment_tbank_repeat_pay',
                'payment_tbank_enable_saved_cards',
                'payment_tbank_allow_pay_later',
                'payment_tbank_admin_only',
                'payment_tbank_send_basket_items',
                'payment_tbank_normalize_phone_e164',
                'payment_tbank_notify_authorized',
                'payment_tbank_notify_confirmed',
                'payment_tbank_logging_enabled',
                'payment_tbank_mask_sensitive',
            ];
            foreach ($checkboxKeys as $cbKey) {
                $post[$cbKey] = !empty($post[$cbKey]) ? 1 : 0;
            }

            // Normalize Payment Form display mode (redirect vs embedded iFrame)
            $formModePost = (string)($post['payment_tbank_form_mode'] ?? 'redirect');
            $post['payment_tbank_form_mode'] = in_array($formModePost, ['redirect', 'iframe'], true) ? $formModePost : 'redirect';

            // Normalize 3-scenario Flow Mode (immediate / deferred / stock_check) & Pay Link settings
            $flowModePost = (string)($post['payment_tbank_flow_mode'] ?? 'immediate');
            $post['payment_tbank_flow_mode'] = in_array($flowModePost, ['immediate', 'deferred', 'stock_check'], true) ? $flowModePost : 'immediate';

            $deferredStatusPost = (int)($post['payment_tbank_deferred_status_id'] ?? 0);
            if ($deferredStatusPost <= 0) {
                $deferredStatusPost = (int)($post['payment_tbank_order_status_new'] ?? 1) ?: 1;
            }
            $post['payment_tbank_deferred_status_id'] = $deferredStatusPost;

            $cleanAllowedPayStatuses = [];
            if (isset($post['payment_tbank_allowed_pay_statuses']) && is_array($post['payment_tbank_allowed_pay_statuses'])) {
                foreach ($post['payment_tbank_allowed_pay_statuses'] as $stId) {
                    $stInt = (int)$stId;
                    if ($stInt > 0) {
                        $cleanAllowedPayStatuses[$stInt] = $stInt;
                    }
                }
            }
            $post['payment_tbank_allowed_pay_statuses'] = array_values($cleanAllowedPayStatuses);
            $post['payment_tbank_auto_email_pay_link']  = !empty($post['payment_tbank_auto_email_pay_link']) ? 1 : 0;
            $post['payment_tbank_pay_link_subject']     = trim((string)($post['payment_tbank_pay_link_subject'] ?? ''));
            $post['payment_tbank_pay_link_body']        = trim((string)($post['payment_tbank_pay_link_body'] ?? ''));

            // Normalize Payment Amount, Prepayment, Commission & SBP Discount
            $amountModePost = (string)($post['payment_tbank_amount_mode'] ?? 'full');
            $post['payment_tbank_amount_mode']          = in_array($amountModePost, ['full', 'without_shipping', 'percent', 'fixed'], true) ? $amountModePost : 'full';
            $post['payment_tbank_prepayment_percent']   = max(1, min(100, (float)str_replace(',', '.', (string)($post['payment_tbank_prepayment_percent'] ?? 30))));
            $post['payment_tbank_prepayment_fixed']     = max(1, (float)str_replace(',', '.', (string)($post['payment_tbank_prepayment_fixed'] ?? 1000)));
            // New payments use the OpenCart price independently of the chosen channel.
            $post['payment_tbank_fee_mode'] = 'none';
            $post['payment_tbank_fee_percent'] = 0;
            $post['payment_tbank_sbp_discount_percent'] = 0;

            // Normalize Visibility Limits & Custom Texts
            $cleanCustomerGroups = [];
            if (isset($post['payment_tbank_customer_groups']) && is_array($post['payment_tbank_customer_groups'])) {
                foreach ($post['payment_tbank_customer_groups'] as $cgId) {
                    $cgInt = (int)$cgId;
                    if ($cgInt > 0) {
                        $cleanCustomerGroups[$cgInt] = $cgInt;
                    }
                }
            }
            $post['payment_tbank_customer_groups']      = array_values($cleanCustomerGroups);
            $post['payment_tbank_shipping_codes']       = trim((string)($post['payment_tbank_shipping_codes'] ?? ''));
            $post['payment_tbank_checkout_instruction'] = trim((string)($post['payment_tbank_checkout_instruction'] ?? ''));
            $post['payment_tbank_success_text']         = trim((string)($post['payment_tbank_success_text'] ?? ''));
            $post['payment_tbank_fail_text']            = trim((string)($post['payment_tbank_fail_text'] ?? ''));

            // Currency is merchant-configurable. The client always negotiates transport.
            unset($post['payment_tbank_http_transport']);

            // Normalize receipt summary/shipping labels
            $post['payment_tbank_order_summary_name']    = trim((string)($post['payment_tbank_order_summary_name'] ?? ''));
            $post['payment_tbank_shipping_receipt_name'] = trim((string)($post['payment_tbank_shipping_receipt_name'] ?? ''));

            // Preserve saved fiscal settings when inputs are disabled in UI (fiscal_enabled == 0)
            if (empty($post['payment_tbank_fiscal_enabled'])) {
                $preserveFiscalKeys = [
                    'payment_tbank_ffd_version',
                    'payment_tbank_taxation',
                    'payment_tbank_payment_method',
                    'payment_tbank_payment_object',
                    'payment_tbank_vat_mode',
                    'payment_tbank_default_vat',
                    'payment_tbank_shipping_vat',
                    'payment_tbank_tax_class_map',
                    'payment_tbank_measurement_unit',
                    'payment_tbank_receipt_item_name_mode',
                    'payment_tbank_email_company',
                    'payment_tbank_fallback_email',
                    'payment_tbank_marking_enabled',
                    'payment_tbank_closing_receipt_mode',
                    'payment_tbank_closing_receipt_status_id',
                    'payment_tbank_send_basket_items',
                    'payment_tbank_order_summary_name',
                    'payment_tbank_shipping_receipt_name',
                    'payment_tbank_normalize_phone_e164',
                ];
                foreach ($preserveFiscalKeys as $fKey) {
                    if ($hasStoreCfg($fKey)) {
                        $post[$fKey] = $getStoreCfg($fKey);
                    }
                }
                $post['payment_tbank_auto_closing_receipt'] = 0;
            } else {
                // Normalize VAT rates to match payment_method per FNS 54-FZ rules (calculated for prepayment, direct for full payment)
                require_once DIR_SYSTEM . 'library/tbank/TbankReceiptBuilder.php';
                $pmPost = (string)($post['payment_tbank_payment_method'] ?? 'full_prepayment');
                $post['payment_tbank_default_vat']  = TbankReceiptBuilder::normalizeVatForMethod((string)($post['payment_tbank_default_vat'] ?? 'vat105'), $pmPost);
                $post['payment_tbank_shipping_vat'] = TbankReceiptBuilder::normalizeVatForMethod((string)($post['payment_tbank_shipping_vat'] ?? 'vat105'), $pmPost);

                $vatModePost = (string)($post['payment_tbank_vat_mode'] ?? 'single');
                $post['payment_tbank_vat_mode'] = in_array($vatModePost, ['single', 'by_tax_class'], true) ? $vatModePost : 'single';

                $itemNameModePost = (string)($post['payment_tbank_receipt_item_name_mode'] ?? 'name_options');
                $post['payment_tbank_receipt_item_name_mode'] = in_array($itemNameModePost, ['name', 'name_options', 'name_model', 'name_model_options'], true)
                    ? $itemNameModePost
                    : 'name_options';

                $post['payment_tbank_email_company'] = trim((string)($post['payment_tbank_email_company'] ?? ''));

                // Keep marking intent when a receipt setting is edited. Checkout checks compatibility.
                $post['payment_tbank_marking_enabled'] = (int)!empty($post['payment_tbank_marking_enabled']);

                $cleanTaxMap = [];
                if (isset($post['payment_tbank_tax_class_map']) && is_array($post['payment_tbank_tax_class_map'])) {
                    foreach ($post['payment_tbank_tax_class_map'] as $tcId => $tcVat) {
                        $tcIdInt = (int)$tcId;
                        $tcVatStr = trim((string)$tcVat);
                        if ($tcIdInt > 0 && $tcVatStr !== '' && TbankReceiptBuilder::isValidVat($tcVatStr)) {
                            $cleanTaxMap[$tcIdInt] = TbankReceiptBuilder::toDirectVat($tcVatStr);
                        }
                    }
                }
                $post['payment_tbank_tax_class_map'] = $cleanTaxMap;

                $closingModePost = (string)($post['payment_tbank_closing_receipt_mode'] ?? 'manual');
                if (!in_array($closingModePost, ['disabled', 'manual', 'auto_on_status'], true)) {
                    $closingModePost = 'manual';
                }
                $post['payment_tbank_closing_receipt_status_id'] = (int)($post['payment_tbank_closing_receipt_status_id']
                    ?? $getStoreCfg('payment_tbank_closing_receipt_status_id'));

                $post['payment_tbank_closing_receipt_mode'] = $closingModePost;
                $post['payment_tbank_auto_closing_receipt'] = ($closingModePost !== 'disabled') ? 1 : 0;
            }

            // Normalize optional two-stage Auto-Confirm settings
            $payTypePost = (string)($post['payment_tbank_pay_type'] ?? 'O');
            $autoConfirmModePost = (string)($post['payment_tbank_auto_confirm_mode'] ?? 'manual');
            if (!in_array($autoConfirmModePost, ['manual', 'auto_on_status'], true)) {
                $autoConfirmModePost = 'manual';
            }
            $post['payment_tbank_auto_confirm_status_id'] = (int)($post['payment_tbank_auto_confirm_status_id']
                ?? $getStoreCfg('payment_tbank_auto_confirm_status_id'));
            $post['payment_tbank_auto_confirm_mode']      = ($payTypePost === 'T') ? $autoConfirmModePost : 'manual';

            if (empty(trim((string)($post['payment_tbank_ssl_mode'] ?? '')))) {
                $post['payment_tbank_ssl_mode'] = 'mincifry_bundle';
            }

            $this->model_setting_setting->editSetting('payment_tbank', $post, $storeId);
            $this->model_extension_payment_tbank->ensureEvents();
            $message = $this->lang('text_success', 'Настройки модуля Т-Банк успешно сохранены!');
            if ($applyInline) {
                unset($post['payment_tbank_secret_key'], $post['payment_tbank_activation_receipt'], $post[$profileKey]);
                $post['payment_tbank_terminal_key'] = $postedTerminal;
                $post['payment_tbank_environment'] = $post['payment_tbank_environment'] ?? $getStoreCfg('payment_tbank_environment');
                $this->sendJson([
                    'success' => true,
                    'message' => $message,
                    'settings' => array_filter($post, static function ($key): bool {
                        return strpos((string)$key, 'payment_tbank_') === 0;
                    }, ARRAY_FILTER_USE_KEY),
                    'has_secret_saved' => $hasSavedSecret,
                    'mark_has_password' => (!empty($markProfile['password']) || !empty($markProfile['cipher'])),
                    'mark_issues' => $this->markReadiness($markProfile, $registration, array_replace($localSettings, $post), $storeId),
                    'mark_registration_name' => $registration ? \TbankMarkingProviders::NAMES[$registration['provider']] : '',
                    'mark_registration_binding' => $registration['binding'] ?? '',
                    'activation_label' => $activationLabel,
                ]);
                return;
            }

            $this->session->data['success'] = $message;
            if ($isApplyAction) {
                $this->response->redirect($this->url->link(
                    'extension/payment/tbank',
                    'user_token=' . $this->session->data['user_token'] . ($storeId > 0 ? '&store_id=' . $storeId : ''),
                    true
                ));
                return;
            }

            $this->response->redirect($this->url->link(
                'marketplace/extension',
                'user_token=' . $this->session->data['user_token'] . '&type=payment',
                true
            ));
            return;
        }

        if ($applyInline) {
            $this->sendJson(['success' => false, 'errors' => array_values(array_filter($this->error))]);
            return;
        }

        // Explicit UI labels with guaranteed Russian fallbacks (prevents blank tabs on partial/cached lang files)
        $data['activation_label'] = $activationLabel;
        $data['heading_title']    = $headingTitle;
        $data['text_edit']        = $this->lang('text_edit', 'Настройки платёжного модуля Т-Банк');
        $data['text_enabled']     = $this->lang('text_enabled', 'Включено');
        $data['text_disabled']    = $this->lang('text_disabled', 'Отключено');
        $data['text_all_zones']   = $this->lang('text_all_zones', 'Все регионы');
        $data['tab_connection']   = $this->lang('tab_connection', 'Подключение');
        $data['tab_payment']      = $this->lang('tab_payment', 'Детали и способы оплаты');
        $data['tab_statuses']     = $this->lang('tab_statuses', 'Статусы заказов');
        $data['tab_fiscal']       = $this->lang('tab_fiscal', '54-ФЗ и Чеки');
        $data['tab_transactions'] = $this->lang('tab_transactions', 'Транзакции');
        $data['tab_logs']         = $this->lang('tab_logs', 'Журнал отладки');
        $data['tab_guide']        = $this->lang('tab_guide', 'Инструкция и подключение Т-Банк');

        $data['error_warning']        = $this->error['warning'] ?? $this->error['auto_status'] ?? '';
        $data['error_terminal_key']   = $this->error['terminal_key'] ?? '';
        $data['error_secret_key']     = $this->error['secret_key'] ?? '';
        $data['error_environment']    = $this->error['environment'] ?? '';
        $data['saved_gateway'] = (string)$getStoreCfg('payment_tbank_environment');
        $data['error_custom_pem']     = $this->error['custom_pem_path'] ?? '';
        $data['error_email_company']  = $this->error['email_company'] ?? '';
        $data['success']              = $this->session->data['success'] ?? '';
        unset($this->session->data['success']);

        $userToken = $this->session->data['user_token'];
        $data['user_token'] = $userToken;

        $data['breadcrumbs'] = [
            [
                'text' => $this->lang('text_home', 'Главная'),
                'href' => $this->url->link('common/dashboard', 'user_token=' . $userToken, true),
            ],
            [
                'text' => $this->lang('text_extension', 'Расширения'),
                'href' => $this->url->link('marketplace/extension', 'user_token=' . $userToken . '&type=payment', true),
            ],
            [
                'text' => $headingTitle,
                'href' => $this->url->link('extension/payment/tbank', 'user_token=' . $userToken, true),
            ],
        ];

        $data['stores']                = $stores;
        $data['mark_registration_binding'] = $registration['binding'] ?? '';
        $data['mark_registration_name'] = $registration ? \TbankMarkingProviders::NAMES[$registration['provider']] : '';
        $data['mark_providers'] = [];
        foreach (\TbankMarkingProviders::NAMES as $id => $name) {
            $data['mark_providers'][] = ['id' => $id, 'name' => $name, 'supported' => array_key_exists($id, \TbankMarkingProviders::ADAPTERS)];
        }
        $fiscalSetting = $getStoreCfg('payment_tbank_fiscal_enabled');
        $itemizedSetting = $getStoreCfg('payment_tbank_send_basket_items');
        $data['mark_issues'] = $markProfileError !== '' ? [$markProfileError]
            : $this->markReadiness($markProfile, $registration, [
                'payment_tbank_fiscal_enabled' => $fiscalSetting ?? false,
                'payment_tbank_ffd_version' => $getStoreCfg('payment_tbank_ffd_version') ?: '1.2',
                'payment_tbank_send_basket_items' => $itemizedSetting ?? true,
                'payment_tbank_payment_method' => $getStoreCfg('payment_tbank_payment_method') ?: 'full_prepayment',
                'payment_tbank_closing_receipt_mode' => $this->resolveClosingReceiptMode($storeId),
            ], $storeId);
        $data['mark_has_password'] = (!empty($markProfile['password']) || !empty($markProfile['cipher']));
        unset($markProfile['password'], $markProfile['cipher']);
        $data['mark_cfg'] = $markProfile + ['yes' => 'Да', 'no' => 'Нет', 'attribute' => 0, 'provider' => '', 'mode' => 'scan'];
        foreach (['marked','plain'] as $k) {
            $data['mark_cfg'][$k] = implode(', ', $markProfile[$k] ?? []);
        }
        $data['mark_cfg']['category_ids'] = implode(',', $markProfile['categories'] ?? []);
        $lang = (int)$this->config->get('config_language_id');
        $data['mark_languages'] = $this->db->query("SELECT language_id,name FROM `" . DB_PREFIX . "language` ORDER BY name")->rows;
        $data['mark_cfg']['language'] = $markProfile['language'] ?? $lang;
        $data['mark_columns'] = \TbankMarkingPolicy::catalogFlags($this->db);
        $data['mark_attributes'] = $this->db->query("SELECT attribute_id,name FROM `" . DB_PREFIX . "attribute_description` WHERE language_id=" . $lang . " ORDER BY name")->rows;
        $data['mark_categories'] = $this->db->query("SELECT cp.category_id, GROUP_CONCAT(cd.name ORDER BY cp.level SEPARATOR ' › ') AS name FROM `"
            . DB_PREFIX . "category_path` cp JOIN `" . DB_PREFIX . "category_description` cd ON cd.category_id=cp.path_id AND cd.language_id=" . $lang
            . " JOIN `" . DB_PREFIX . "category_to_store` cs ON cs.category_id=cp.category_id AND cs.store_id=" . $storeId . " GROUP BY cp.category_id ORDER BY name")->rows;
        foreach ($data['mark_categories'] as &$category) {
            $category['selected'] = in_array($category['category_id'], $markProfile['categories'] ?? []);
        }
        unset($category);
        $data['store_id']              = $storeId;
        $data['url_store_switch_base'] = $this->url->link('extension/payment/tbank', 'user_token=' . $userToken, true);

        $data['mark_search_url'] = html_entity_decode($this->url->link('extension/payment/tbank', 'tbank_ajax=mark_product_search&user_token=' . $userToken, true), ENT_QUOTES, 'UTF-8');
        $data['action'] = $this->url->link('extension/payment/tbank', 'user_token=' . $userToken . ($storeId > 0 ? '&store_id=' . $storeId : ''), true);
        $data['cancel'] = $this->url->link('marketplace/extension', 'user_token=' . $userToken . '&type=payment', true);

        // AJAX endpoints for admin panel routed via ?route=extension/payment/tbank&tbank_ajax=...
        $storeQuery = ($storeId > 0 ? '&store_id=' . $storeId : '');
        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        $data['tbank_controller_version'] = TbankApi::MODULE_VERSION;
        $data['tbank_view_version'] = 2;
        $data['url_test_connection']    = $this->url->link('extension/payment/tbank', 'user_token=' . $userToken . '&tbank_ajax=test_connection' . $storeQuery, true);
        $data['url_ensure_certs']       = $this->url->link('extension/payment/tbank', 'user_token=' . $userToken . '&tbank_ajax=ensure_certs', true);
        $data['url_update_certs']       = $this->url->link('extension/payment/tbank', 'user_token=' . $userToken . '&tbank_ajax=update_certs', true);
        $data['url_upload_cert']        = $this->url->link('extension/payment/tbank', 'user_token=' . $userToken . '&tbank_ajax=upload_cert', true);
        $data['url_tx_items']           = $this->url->link('extension/payment/tbank', 'user_token=' . $userToken . '&tbank_ajax=tx_items', true);
        $data['url_tx_list']            = $this->url->link('extension/payment/tbank', 'user_token=' . $userToken . '&tbank_ajax=tx_list' . $storeQuery, true);
        $data['url_tx_action']          = $this->url->link('extension/payment/tbank', 'user_token=' . $userToken . '&tbank_ajax=tx_action', true);
        $data['url_preview_receipt']    = $this->url->link('extension/payment/tbank', 'user_token=' . $userToken . '&tbank_ajax=preview_receipt' . $storeQuery, true);
        $data['url_create_hold_status'] = $this->url->link('extension/payment/tbank', 'user_token=' . $userToken . '&tbank_ajax=create_hold_status', true);
        $data['url_clear_logs']         = $this->url->link('extension/payment/tbank', 'user_token=' . $userToken . '&tbank_ajax=clear_logs', true);
        $data['url_geo_zones']          = $this->url->link('localisation/geo_zone', 'user_token=' . $userToken, true);
        $data['url_order_statuses']     = $this->url->link('localisation/order_status', 'user_token=' . $userToken, true);
        $data['url_tax_classes']        = $this->url->link('localisation/tax_class', 'user_token=' . $userToken, true);
        $data['url_modifications']      = $this->url->link('marketplace/modification', 'user_token=' . $userToken, true);

        // Partner / Referral URL for connecting T-Bank Acquiring
        $data['tbank_referral_url'] = 'https://www.tbank.ru/business/kassa/?partnerId=OPENCART3_PARTNER&promo=OPENCART3_PARTNER&utm_source=opencart3_tbank_module&utm_medium=partner&utm_campaign=opencart3_acquiring';

        // Storefront Webhook & Return URLs (reflect selected store in multi-store mode)
        $catalogBase = $defaultStoreUrl;
        foreach ($stores as $stItem) {
            if ((int)$stItem['store_id'] === $storeId && !empty($stItem['url'])) {
                $catalogBase = (string)$stItem['url'];
                break;
            }
        }
        $data['webhook_url']  = rtrim($catalogBase, '/') . '/index.php?route=extension/payment/tbank/webhook';
        $data['callback_url'] = rtrim($catalogBase, '/') . '/index.php?route=extension/payment/tbank/callback';
        $data['success_url']  = rtrim($catalogBase, '/') . '/index.php?route=extension/payment/tbank/success';
        $data['fail_url']     = rtrim($catalogBase, '/') . '/index.php?route=extension/payment/tbank/fail';

        $orderStatuses          = $this->model_localisation_order_status->getOrderStatuses();
        $data['order_statuses'] = $orderStatuses;
        $data['geo_zones']      = $this->model_localisation_geo_zone->getGeoZones();
        $data['tax_classes']    = $this->model_localisation_tax_class->getTaxClasses();
        $data['customer_groups'] = [];
        try {
            $this->load->model('customer/customer_group');
            $data['customer_groups'] = $this->model_customer_customer_group->getCustomerGroups();
        } catch (\Throwable $e) {
            $data['customer_groups'] = [];
        }

        // Check whether recommended dedicated hold status ("Оплата заморожена на карте") already exists
        $holdStatusId = 0;
        foreach ($orderStatuses as $osRow) {
            $osNameLower = function_exists('mb_strtolower')
                ? mb_strtolower(trim((string)($osRow['name'] ?? '')), 'UTF-8')
                : strtolower(trim((string)($osRow['name'] ?? '')));
            if (strpos($osNameLower, 'заморож') !== false || strpos($osNameLower, 'холд') !== false || strpos($osNameLower, 'authorized') !== false) {
                $holdStatusId = (int)$osRow['order_status_id'];
                break;
            }
        }
        $data['hold_status_exists'] = ($holdStatusId > 0);
        $data['hold_status_id']     = $holdStatusId;

        // Smart name-based default status matching across OpenCart / ocStore / LiveStore
        // Prevents broken numeric IDs from falling back to the 1st alphabetical status ("Анулированный")
        $smartStatuses = $this->resolveDefaultOrderStatuses($orderStatuses, [
            'new'             => 1,
            'authorized'      => 2,
            'confirmed'       => 15,
            'partial_refund'  => 11,
            'refunded'        => 11,
            'rejected'        => 10,
        ]);

        $validOrderStatusIds = [];
        foreach ($orderStatuses as $osRow) {
            $osIdInt = (int)($osRow['order_status_id'] ?? 0);
            if ($osIdInt > 0) {
                $validOrderStatusIds[$osIdInt] = true;
            }
        }
        $cfgDeferredStatusId = (int)1;
        $defaultDeferredStatusId = ($cfgDeferredStatusId > 0 && isset($validOrderStatusIds[$cfgDeferredStatusId]))
            ? $cfgDeferredStatusId
            : $smartStatuses['new'];

        $cfgAllowedPayIds = [1];
        $defaultAllowedPayStatuses = [];
        foreach ($cfgAllowedPayIds as $aid) {
            $aidInt = (int)$aid;
            if ($aidInt > 0 && isset($validOrderStatusIds[$aidInt])) {
                $defaultAllowedPayStatuses[$aidInt] = $aidInt;
            }
        }
        $defaultAllowedPayStatuses = !empty($defaultAllowedPayStatuses)
            ? array_values($defaultAllowedPayStatuses)
            : array_values(array_unique(array_filter([$smartStatuses['new'], $smartStatuses['rejected']])));

        // Seamless migration from legacy boolean payment_tbank_auto_closing_receipt -> 3-mode setting
        $defaultClosingMode = 'manual';
        if (!$hasStoreCfg('payment_tbank_closing_receipt_mode') && $hasStoreCfg('payment_tbank_auto_closing_receipt')) {
            $defaultClosingMode = $getStoreCfg('payment_tbank_auto_closing_receipt') ? 'manual' : 'disabled';
        }

        // Default module settings (pre-configured during build)
        $defaults = [
            'payment_tbank_status'                       => 1,
            'payment_tbank_terminal_key'                 => '1700000000000DEMO',
            'payment_tbank_secret_key'                   => '',
            'payment_tbank_environment'                  => 'production_tinkoff',
            'payment_tbank_custom_api_url'               => '',
            'payment_tbank_ssl_mode'                     => 'mincifry_bundle',
            'payment_tbank_custom_pem_path'              => '',
                        'payment_tbank_pay_type'                     => 'O',
            'payment_tbank_flow_mode'                    => 'immediate',
            'payment_tbank_allow_pay_later'              => 0,
            'payment_tbank_deferred_status_id'           => $defaultDeferredStatusId,
            'payment_tbank_allowed_pay_statuses'         => $defaultAllowedPayStatuses,
            'payment_tbank_auto_email_pay_link'          => 0,
            'payment_tbank_pay_link_subject'             => 'Заказ №{order_id} подтверждён — ссылка на оплату ({store_name})',
            'payment_tbank_pay_link_body'                => 'Здравствуйте, {customer_name}!

Ваш заказ №{order_id} на сумму {total} подтверждён и готов к оплате.
Перейдите по защищённой ссылке, чтобы оплатить заказ банковской картой, через СБП или T-Pay:
{pay_url}

С уважением, команда {store_name}.',
            'payment_tbank_amount_mode'                  => 'full',
            'payment_tbank_prepayment_percent'           => 30,
            'payment_tbank_prepayment_fixed'             => 1000,
            'payment_tbank_admin_only'                   => 0,
            'payment_tbank_customer_groups'              => [],
            'payment_tbank_shipping_codes'               => '',
            'payment_tbank_checkout_instruction'         => '',
            'payment_tbank_success_text'                 => '',
            'payment_tbank_fail_text'                    => '',
            'payment_tbank_auto_confirm_mode'            => 'manual',
            'payment_tbank_auto_confirm_status_id'       => $smartStatuses['confirm_trigger'],
            'payment_tbank_enable_card'                  => 1,
            'payment_tbank_enable_sbp_qr'                => 1,
            'payment_tbank_enable_tpay'                  => 1,
            'payment_tbank_repeat_pay'                   => 1,
            'payment_tbank_form_mode'                    => 'redirect',
            'payment_tbank_enable_saved_cards'           => 0,
            'payment_tbank_link_ttl'                     => 60,
            'payment_tbank_language'                     => 'ru',
            'payment_tbank_title'                        => 'Т-Банк (Карта, СБП, T-Pay)',
            'payment_tbank_fiscal_enabled'               => 1,
            'payment_tbank_ffd_version'                  => '1.2',
            'payment_tbank_taxation'                     => 'usn_income',
            'payment_tbank_vat_mode'                     => 'single',
            'payment_tbank_default_vat'                  => 'vat105',
            'payment_tbank_shipping_vat'                 => 'vat105',
            'payment_tbank_tax_class_map'                => [],
            'payment_tbank_payment_method'               => 'full_prepayment',
            'payment_tbank_payment_object'               => 'commodity',
            'payment_tbank_measurement_unit'             => 'шт',
            'payment_tbank_receipt_item_name_mode'       => 'name_options',
            'payment_tbank_send_basket_items'            => 1,
            'payment_tbank_order_summary_name'           => 'Оплата заказа №{order_id}',
            'payment_tbank_shipping_receipt_name'        => '',
            'payment_tbank_normalize_phone_e164'         => 1,
            'payment_tbank_email_company'                => '',
            'payment_tbank_marking_enabled'              => 0,
            'payment_tbank_auto_closing_receipt'         => 1,
            'payment_tbank_closing_receipt_mode'         => $defaultClosingMode,
            'payment_tbank_closing_receipt_status_id'    => $smartStatuses['closing'],
            'payment_tbank_fallback_email'               => $this->getStoreConfigValue($storeId, 'config_email', ''),
            'payment_tbank_order_status_new'             => $smartStatuses['new'],
            'payment_tbank_order_status_authorized'      => $smartStatuses['authorized'],
            'payment_tbank_order_status_confirmed'       => $smartStatuses['confirmed'],
            'payment_tbank_order_status_partial_refund'  => $smartStatuses['partial_refund'],
            'payment_tbank_order_status_refunded'        => $smartStatuses['refunded'],
            'payment_tbank_order_status_rejected'        => $smartStatuses['rejected'],
            'payment_tbank_notify_authorized'            => 0,
            'payment_tbank_notify_confirmed'             => 1,
            'payment_tbank_logging_enabled'              => 1,
            'payment_tbank_mask_sensitive'               => 1,
            'payment_tbank_cron_token'                   => '',
            'payment_tbank_min_total'                    => 0,
            'payment_tbank_max_total'                    => 0,
            'payment_tbank_geo_zone_id'                  => 0,
            'payment_tbank_sort_order'                   => 1,
        ];

        $validStatusIdSet = [];
        foreach ($orderStatuses as $osRow) {
            $validStatusIdSet[(int)$osRow['order_status_id']] = true;
        }
        $statusKeys = [
            'payment_tbank_order_status_new',
            'payment_tbank_order_status_authorized',
            'payment_tbank_order_status_confirmed',
            'payment_tbank_order_status_partial_refund',
            'payment_tbank_order_status_refunded',
            'payment_tbank_order_status_rejected',
            'payment_tbank_deferred_status_id',
            'payment_tbank_closing_receipt_status_id',
            'payment_tbank_auto_confirm_status_id',
        ];
        // Statuses that explicitly allow 0 = "Do not change OpenCart order status"
        $zeroAllowedStatusKeys = [
            'payment_tbank_order_status_authorized',
            'payment_tbank_order_status_confirmed',
            'payment_tbank_order_status_partial_refund',
            'payment_tbank_order_status_refunded',
            'payment_tbank_order_status_rejected',
        ];

        foreach ($defaults as $key => $defaultVal) {
            if (isset($this->request->post[$key])) {
                $data[$key] = $this->request->post[$key];
            } elseif ($hasStoreCfg($key)) {
                $savedVal = $getStoreCfg($key);
                if (in_array($key, $statusKeys, true)) {
                    $savedInt = (int)$savedVal;
                    if ($savedInt === 0 && in_array($key, $zeroAllowedStatusKeys, true)) {
                        $data[$key] = 0;
                    } elseif (!isset($validStatusIdSet[$savedInt])) {
                        $data[$key] = in_array($key, ['payment_tbank_closing_receipt_status_id', 'payment_tbank_auto_confirm_status_id'], true) ? 0 : $defaultVal;
                    } else {
                        $data[$key] = $savedInt;
                    }
                } else {
                    $data[$key] = $savedVal;
                }
            } else {
                $data[$key] = $defaultVal;
            }
        }

        if (!is_array($data['payment_tbank_allowed_pay_statuses'])) {
            $data['payment_tbank_allowed_pay_statuses'] = [];
        } else {
            $data['payment_tbank_allowed_pay_statuses'] = array_values(array_unique(array_filter(array_map('intval', $data['payment_tbank_allowed_pay_statuses']))));
        }
        if (!is_array($data['payment_tbank_customer_groups'])) {
            $data['payment_tbank_customer_groups'] = [];
        } else {
            $data['payment_tbank_customer_groups'] = array_values(array_unique(array_filter(array_map('intval', $data['payment_tbank_customer_groups']))));
        }

        // Always ensure non-empty cryptographically strong Cron token so Cron URL is never blank
        if (strlen(trim((string)$data['payment_tbank_cron_token'])) < 16) {
            $data['payment_tbank_cron_token'] = $this->generateSecureToken();
        }

        $data['has_secret_saved'] = !empty($getStoreCfg('payment_tbank_secret_key'));
        $data['cron_url']         = rtrim($catalogBase, '/') . '/index.php?route=extension/payment/tbank/cronSync&key=' . urlencode((string)$data['payment_tbank_cron_token']);
        $cronCliScript            = rtrim(str_replace('\\', '/', DIR_SYSTEM), '/') . '/library/tbank/cron_sync.php';
        $data['cron_cli_command'] = 'php ' . $cronCliScript . ($storeId > 0 ? ' --store-id=' . $storeId : '');
        $data['cron_cli_crontab'] = '*/10 * * * * ' . $data['cron_cli_command'] . ' > /dev/null 2>&1';

        // Fast local inspection of Mincifry CA bundle (< 2ms, ZERO network calls during page render)
        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        $certInfo = TbankApi::inspectMincifryBundle();
        $data['cert_info']             = $certInfo;
        $data['mincifry_cert_ready']   = !empty($certInfo['valid']);
        $data['mincifry_cert_path']    = (string)($certInfo['path'] ?? '');
        $data['mincifry_cert_updated'] = (string)($certInfo['updated_at'] ?? '');

        // Self-healing DB schema & all 4 OpenCart 3 native Events (Zero-OCMOD)
        $this->model_extension_payment_tbank->ensureClosingReceiptColumn();
        $this->model_extension_payment_tbank->ensureSavedCardsTable();
        $this->model_extension_payment_tbank->ensureEvents();
        $data['has_legacy_ocmod']         = $this->model_extension_payment_tbank->hasLegacyOcmod();
        $canSendClosing = $this->isClosingReceiptAllowed($storeId);
        $data['can_send_closing_receipt'] = $canSendClosing;

        // Load paginated transactions & logs for admin tabs (server-side filter/search/pagination, strictly store-scoped by oc_order.store_id)
        $filterOrderId = isset($this->request->get['filter_order_id']) ? trim((string)$this->request->get['filter_order_id']) : '';
        $filterStatus  = isset($this->request->get['filter_status']) ? trim((string)$this->request->get['filter_status']) : '';
        $txStoreScope  = (count($stores) > 1 && trim((string)($this->request->get['tx_store_scope'] ?? 'current')) === 'all') ? 'all' : 'current';
        $txLimit       = 25;
        $txPage        = max(1, (int)($this->request->get['tx_page'] ?? 1));
        $txFilter      = [
            'filter_order_id' => $filterOrderId,
            'filter_status'   => $filterStatus,
            'filter_store_id' => $txStoreScope === 'all' ? null : $storeId,
            'start'           => ($txPage - 1) * $txLimit,
            'limit'           => $txLimit,
        ];

        $data['filter_order_id'] = $filterOrderId;
        $data['filter_status']   = $filterStatus;
        $data['tx_store_scope']  = $txStoreScope;
        $txTotal                 = $this->model_extension_payment_tbank->getTransactionsTotal($txFilter);
        $rawTransactions         = $this->model_extension_payment_tbank->getTransactions($txFilter);
        $data += $this->adminHelp();
        $data['mark_check_js'] = file_get_contents(DIR_SYSTEM . 'library/tbank/marking-check.js');
        $data['closing_receipt_result_js'] = file_get_contents(DIR_SYSTEM . 'library/tbank/closing-receipt-result.js');
        $data['payment_state_css'] = file_get_contents(DIR_SYSTEM . 'library/tbank/payment-state.css');
        $data['transactions']    = $this->enrichTransactionsForUi($rawTransactions, $canSendClosing);
        $data['tx_total']        = $txTotal;
        $data['tx_page']         = $txPage;
        $data['tx_limit']        = $txLimit;
        $data['tx_total_pages']  = max(1, (int)ceil($txTotal / $txLimit));
        $data['recent_logs']     = $this->model_extension_payment_tbank->getLogs(60);

        $data['header']      = $this->load->controller('common/header');
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['footer']      = $this->load->controller('common/footer');

        $this->response->setOutput($this->load->view('extension/payment/tbank', $data));
    }

    /**
     * OpenCart 3 Native Event Handler: admin/view/sale/order_info/before
     * Injects T-Bank payment management tab into Admin -> Sale -> Order Info (Zero-OCMOD).
     * Includes duplicate-tab guard so upgrading from older OCMOD versions never duplicates the tab.
     */
    public function onAdminOrderInfoBefore(&$route, &$data, &$template = null): void
    {
        $orderId = (int)($data['order_id'] ?? ($this->request->get['order_id'] ?? 0));
        if ($orderId <= 0) {
            return;
        }

        if (!isset($data['tabs']) || !is_array($data['tabs'])) {
            $data['tabs'] = [];
        }
        foreach ($data['tabs'] as $existingTab) {
            if (($existingTab['code'] ?? '') === 'tbank') {
                return;
            }
        }

        try {
            $this->load->model('sale/order');
            $orderInfo = $this->model_sale_order->getOrder($orderId);
            if (!$orderInfo || ($orderInfo['payment_code'] ?? '') !== 'tbank') {
                return;
            }
            $orderStoreId = (int)($orderInfo['store_id'] ?? 0);
            if (!$this->getStoreSettingValue($orderStoreId, 'payment_tbank_status', false)) {
                return;
            }
            $content = $this->orderTab(['order_id' => $orderId]);
            if ($content !== '') {
                $data['tabs'][] = [
                    'code'    => 'tbank',
                    'title'   => 'Т-Банк Эквайринг',
                    'content' => $content,
                ];
            }
        } catch (\Throwable $e) {
            // Never break Admin Order Info view
        }
    }

    /**
     * Renders T-Bank panel inside Admin -> Sale -> Order Info (triggered by native OpenCart 3 Event).
     */
    public function orderTab(array $args = []): string
    {
        $orderId = (int)($args['order_id'] ?? ($this->request->get['order_id'] ?? 0));
        if ($orderId <= 0 || !$this->user->hasPermission('access', 'sale/order')) {
            return '';
        }

        $this->load->model('extension/payment/tbank');
        $this->load->model('sale/order');
        $this->load->model('localisation/order_status');
        $this->model_extension_payment_tbank->ensureClosingReceiptColumn();

        $orderInfo       = $this->model_sale_order->getOrder($orderId);
        if (!$orderInfo || ($orderInfo['payment_code'] ?? '') !== 'tbank') {
            return '';
        }
        $orderStoreId    = (int)($orderInfo['store_id'] ?? 0);
        $rawTransactions = $this->model_extension_payment_tbank->getTransactionsByOrderId($orderId);
        $canSendClosing  = $this->isClosingReceiptAllowed($orderStoreId);
        require_once DIR_SYSTEM . 'library/tbank/TbankFiscalDocuments.php';
        foreach ($rawTransactions as &$payment) {
            $payment['receipt_icons'] = [];
            try {
                foreach (\TbankFiscalDocuments::forPayment($payment) as $id => $doc) {
                    $view = \TbankFiscalDocuments::view($doc);
                    $payment['receipt_icons'][] = ['id' => $id, 'title' => $view['title'],
                        'json' => json_encode($view, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
                }
            } catch (\Throwable $error) {
                $payment['receipt_icons'] = [];
                $payment['receipt_read_error'] = true;
            }
            $payment['awaiting_receipt'] = !$payment['receipt_icons'] && empty($payment['fiscal_evidence_json'])
                && !empty($payment['fiscal_receipt_json']) && in_array($payment['status'], ['CONFIRMED', 'PARTIAL_REFUNDED', 'REFUNDED'], true);
        }
        unset($payment);
        $transactions    = $this->enrichTransactionsForUi($rawTransactions, $canSendClosing, $orderStoreId, (int)$orderInfo['order_status_id']);

        $isOrderPaid = false;
        foreach ($transactions as $txRow) {
            if (in_array(strtoupper((string)($txRow['status'] ?? '')), ['AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'REFUNDED', 'PARTIAL_REVERSED'], true)) {
                $isOrderPaid = true;
                break;
            }
        }

        $payLinkUrl           = '';
        $payLinkActive        = false;
        $allowedStatusNames   = [];
        $payLinkEmailTo       = '';
        $payLinkEmailSubject  = '';
        $payLinkEmailBody     = '';
        $lastPayLinkSent      = null;

        if ($orderInfo && !$isOrderPaid) {
            $secretKey    = $this->getOrderStoreSetting($orderStoreId, 'payment_tbank_secret_key');
            if ($secretKey !== '') {
                $catalogBase = $this->resolveOrderStoreBaseUrl($orderInfo);
                $sig = $this->signPayLink($orderInfo, $orderStoreId);
                $payLinkUrl  = rtrim($catalogBase, '/') . '/index.php?route=extension/payment/tbank/repay&order_id=' . $orderId . '&sig=' . $sig;
            }

            $allowedIds = $this->getAllowedPayStatusIds($orderStoreId);
            $curStatus  = (int)($orderInfo['order_status_id'] ?? 0);
            $payLinkActive = empty($allowedIds) || in_array($curStatus, $allowedIds, true);

            if (!empty($allowedIds)) {
                foreach ($this->model_localisation_order_status->getOrderStatuses() as $osRow) {
                    if (in_array((int)$osRow['order_status_id'], $allowedIds, true)) {
                        $allowedStatusNames[] = (string)$osRow['name'];
                    }
                }
            }

            $storeName    = html_entity_decode((string)(($orderInfo['store_name'] ?? '') !== '' ? $orderInfo['store_name'] : $this->config->get('config_name')), ENT_QUOTES, 'UTF-8');
            $customerName = trim((string)($orderInfo['firstname'] ?? '') . ' ' . (string)($orderInfo['lastname'] ?? ''));
            if ($customerName === '') {
                $customerName = 'Покупатель';
            }
            $totalFormatted = $this->currency->format(
                (float)($orderInfo['total'] ?? 0),
                (string)($orderInfo['currency_code'] ?? $this->getStoreConfigValue($orderStoreId, 'config_currency', 'RUB')),
                (float)($orderInfo['currency_value'] ?? 1.0)
            );

            $subjectTpl = $this->getOrderStoreSetting($orderStoreId, 'payment_tbank_pay_link_subject');
            if ($subjectTpl === '') {
                $subjectTpl = 'Заказ №{order_id} подтверждён — ссылка на оплату ({store_name})';
            }
            $bodyTpl = $this->getOrderStoreSetting($orderStoreId, 'payment_tbank_pay_link_body');
            if ($bodyTpl === '') {
                $bodyTpl = "Здравствуйте, {customer_name}!\n\nВаш заказ №{order_id} на сумму {total} подтверждён и готов к оплате.\nПерейдите по защищённой ссылке, чтобы оплатить заказ банковской картой, через СБП или T-Pay:\n{pay_url}\n\nС уважением, команда {store_name}.";
            }
            $replace = [
                '{order_id}'      => (string)$orderId,
                '{customer_name}' => $customerName,
                '{total}'         => $totalFormatted,
                '{pay_url}'       => $payLinkUrl,
                '{store_name}'    => $storeName,
            ];
            $payLinkEmailTo      = trim((string)($orderInfo['email'] ?? ''));
            $payLinkEmailSubject = trim(preg_replace('/[\r\n]+/', ' ', strtr($subjectTpl, $replace)));
            $payLinkEmailBody    = trim(strtr($bodyTpl, $replace));
            $lastPayLinkSent     = $this->model_extension_payment_tbank->getLastPayLinkEmailLog($orderId);
        }

        $data = [
            'order_id'                 => $orderId,
            'order_status_id'          => (int)($orderInfo['order_status_id'] ?? 0),
            'fragment_only'            => !empty($args['fragment_only']),
            'mark_check_js' => file_get_contents(DIR_SYSTEM . 'library/tbank/marking-check.js'),
            'closing_receipt_result_js' => empty($args['fragment_only']) ? file_get_contents(DIR_SYSTEM . 'library/tbank/closing-receipt-result.js') : '',
            'payment_state_css'        => empty($args['fragment_only']) ? file_get_contents(DIR_SYSTEM . 'library/tbank/payment-state.css') : '',
            'transactions'             => $transactions,
            'is_order_paid'            => $isOrderPaid,
            'pay_link_url'             => $payLinkUrl,
            'pay_link_active'          => $payLinkActive,
            'allowed_pay_status_names' => $allowedStatusNames,
            'pay_link_email_to'        => $payLinkEmailTo,
            'pay_link_email_subject'   => $payLinkEmailSubject,
            'pay_link_email_body'      => $payLinkEmailBody,
            'last_pay_link_sent'       => $lastPayLinkSent,
            'can_send_closing_receipt' => $canSendClosing,
            'url_order_panel'          => $this->url->link(
                'extension/payment/tbank',
                'user_token=' . $this->session->data['user_token'] . '&tbank_ajax=order_panel',
                true
            ),
            'url_order_history'        => $this->url->link(
                'sale/order/history',
                'user_token=' . $this->session->data['user_token'] . '&order_id=' . $orderId,
                true
            ),
            'url_tx_items'             => $this->url->link(
                'extension/payment/tbank',
                'user_token=' . $this->session->data['user_token'] . '&tbank_ajax=tx_items',
                true
            ),
            'url_tx_action'            => $this->url->link(
                'extension/payment/tbank',
                'user_token=' . $this->session->data['user_token'] . '&tbank_ajax=tx_action',
                true
            ),
            'receipt_documents_js'     => empty($args['fragment_only']) ? file_get_contents(DIR_SYSTEM . 'library/tbank/receipt-documents.js') : '',
            'receipt_email'            => filter_var($orderInfo['email'] ?? '', FILTER_VALIDATE_EMAIL) ?: '',
            'can_manage_documents'     => $this->user->hasPermission('modify', 'extension/payment/tbank') && $this->user->hasPermission('access', 'sale/order'),
            'url_receipt_document'     => $this->url->link('extension/payment/tbank', 'user_token=' . $this->session->data['user_token'] . '&tbank_ajax=receipt_document', true),
            'url_send_pay_link'        => $this->url->link(
                'extension/payment/tbank',
                'user_token=' . $this->session->data['user_token'] . '&tbank_ajax=send_pay_link',
                true
            ),
        ];
        if (empty($args['fragment_only'])) {
            $data += $this->adminHelp();
        }

        return $this->load->view('extension/payment/tbank_order_tab', $data);
    }

    public function refreshOrderPanel(): void
    {
        if (!$this->requirePostAndPermission()) {
            return;
        }
        if (!$this->user->hasPermission('access', 'sale/order')) {
            $this->response->addHeader($this->request->server['SERVER_PROTOCOL'] . ' 403 Forbidden');
            $this->sendJson(['success' => false, 'error' => 'Недостаточно прав для просмотра заказа.']);
            return;
        }

        $orderId = (int)($this->request->post['order_id'] ?? 0);
        $html = $this->orderTab(['order_id' => $orderId, 'fragment_only' => true]);
        $this->sendJson($html !== ''
            ? ['success' => true, 'html' => $html]
            : ['success' => false, 'error' => 'Заказ Т-Банка недоступен.']);
    }

    /**
     * AJAX POST: Send signed payment link email to customer directly from Admin Order Card.
     */
    private function signPayLink(array $order, int $storeId): string
    {
        require_once DIR_SYSTEM . 'library/tbank/TbankPayLinks.php';
        return (new \TbankPayLinks($this->db))->sign($order, $storeId);
    }

    public function sendPayLink(): void
    {
        if (!$this->requirePostAndPermission()) {
            return;
        }

        $orderId = (int)($this->request->post['order_id'] ?? 0);
        $toEmail = trim(preg_replace('/[\r\n]+/', '', (string)($this->request->post['email'] ?? '')));
        $subject = trim(preg_replace('/[\r\n]+/', ' ', (string)($this->request->post['subject'] ?? '')));
        $body    = trim((string)($this->request->post['body'] ?? ''));

        if ($orderId <= 0) {
            $this->sendJson(['success' => false, 'error' => 'Некорректный номер заказа.']);
            return;
        }
        if ($toEmail === '' || filter_var($toEmail, FILTER_VALIDATE_EMAIL) === false) {
            $this->sendJson(['success' => false, 'error' => 'Укажите корректный e-mail покупателя.']);
            return;
        }
        if ($subject === '' || $body === '') {
            $this->sendJson(['success' => false, 'error' => 'Укажите тему и текст письма.']);
            return;
        }

        $this->load->model('sale/order');
        $this->load->model('extension/payment/tbank');
        $orderInfo = $this->model_sale_order->getOrder($orderId);
        if (!$orderInfo) {
            $this->sendJson(['success' => false, 'error' => 'Заказ #' . $orderId . ' не найден.']);
            return;
        }

        $orderStoreId = (int)($orderInfo['store_id'] ?? 0);
        $secretKey    = $this->getOrderStoreSetting($orderStoreId, 'payment_tbank_secret_key');
        if ($secretKey === '') {
            $this->sendJson(['success' => false, 'error' => 'Сначала сохраните пароль терминала в настройках модуля Т-Банк.']);
            return;
        }

        $this->load->model('extension/payment/tbank');
        if ($this->model_extension_payment_tbank->ensureClosingReceiptColumn() === false) {
            $this->sendJson(['success' => false, 'error' => 'Не удалось подготовить хранилище ссылок на оплату.']);
            return;
        }
        $catalogBase = $this->resolveOrderStoreBaseUrl($orderInfo);
        $sig = $this->signPayLink($orderInfo, $orderStoreId);
        $payLinkUrl  = rtrim($catalogBase, '/') . '/index.php?route=extension/payment/tbank/repay&order_id=' . $orderId . '&sig=' . $sig;
        $storeName   = html_entity_decode((string)($orderInfo['store_name'] ?: $this->getStoreConfigValue($orderStoreId, 'config_name', $this->config->get('config_name'))), ENT_QUOTES, 'UTF-8');

        try {
            $mail = $this->orderMail($orderStoreId, $storeName, $toEmail);
            $mail->setSubject($subject);
            $mail->setText($body);

            $safeBodyHtml = nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8'));
            $safeUrl      = htmlspecialchars($payLinkUrl, ENT_QUOTES, 'UTF-8');
            $safeStore    = htmlspecialchars($storeName, ENT_QUOTES, 'UTF-8');
            $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.6;color:#111317;max-width:600px;margin:0 auto;padding:20px;border:1px solid #e5e7eb;border-radius:8px;">'
                . '<div style="font-size:16px;font-weight:700;margin-bottom:14px;">' . $safeStore . '</div>'
                . '<div style="margin-bottom:18px;">' . $safeBodyHtml . '</div>'
                . '<div style="margin:20px 0;"><a href="' . $safeUrl . '" style="display:inline-block;background:#FFDD2D;color:#111317;text-decoration:none;font-weight:700;padding:12px 22px;border-radius:6px;">Перейти к оплате</a></div>'
                . '</div>';
            $mail->setHtml($html);
            $mail->send();

            $this->model_extension_payment_tbank->addLog('INFO', 'PayLinkEmail:Sent', [
                'source' => 'admin_manual',
                'sent'   => true,
            ], $orderId);
            $this->model_extension_payment_tbank->addSilentOrderHistoryNote(
                $orderId,
                'Т-Банк (админка): менеджер отправил ссылку на оплату на ' . $toEmail . '.'
            );

            $this->sendJson([
                'success' => true,
                'email'   => $toEmail,
                'sent_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            $this->sendJson([
                'success' => false,
                'error'   => 'Не удалось отправить письмо через почтовую службу OpenCart: ' . $e->getMessage(),
            ]);
        }
    }

    private function receiptDocumentAction(): void
    {
        if (!$this->requirePostAndPermission()) return;
        $token = $this->request->get['user_token'] ?? '';
        $expected = $this->session->data['user_token'] ?? '';
        if (!is_string($token) || !is_string($expected) || $expected === '' || !hash_equals($expected, $token)
            || !$this->user->hasPermission('access', 'sale/order')) {
            $this->sendJson(['success' => false, 'error' => 'Доступ к действиям с чеком закрыт.']);
            return;
        }
        $post = $this->request->post;
        $paymentId = $post['payment_id'] ?? '';
        $id = $post['document_id'] ?? '';
        $orderId = (int)($post['order_id'] ?? 0);
        $action = $post['action'] ?? '';
        if ($orderId < 1 || !is_string($paymentId) || !preg_match('/\A[0-9]{1,32}\z/', $paymentId)
            || !is_string($id) || !preg_match('/\A[0-9]{16}-[0-9]{1,10}\z/', $id) || !in_array($action, ['label', 'email'], true)) {
            $this->sendJson(['success' => false, 'error' => 'Некорректный запрос по чеку.']);
            return;
        }
        $this->load->model('sale/order');
        $this->load->model('extension/payment/tbank');
        $model = $this->model_extension_payment_tbank;
        $orderInfo = $this->model_sale_order->getOrder($orderId);
        if (!$orderInfo || ($orderInfo['payment_code'] ?? '') !== 'tbank' || $model->ensureClosingReceiptColumn() === false) {
            $this->sendJson(['success' => false, 'error' => 'Заказ или хранилище чеков недоступны.']);
            return;
        }
        require_once DIR_SYSTEM . 'library/tbank/TbankFiscalDocuments.php';
        $lock = 'tbank_wh_' . substr($paymentId, 0, 32);
        if (!$model->acquireAdvisoryLock($lock, 3)) {
            $this->sendJson(['success' => false, 'error' => 'Данные платежа обновляются. Повторите действие через несколько секунд.']);
            return;
        }
        try {
            $tx = $model->getTransactionByPaymentId($paymentId);
            $docs = $tx && (int)$tx['order_id'] === $orderId && (string)$tx['payment_id'] === $paymentId ? \TbankFiscalDocuments::forPayment($tx) : [];
            if (!isset($docs[$id]) || !empty($docs[$id]['conflict'])) {
                $this->sendJson(['success' => false, 'error' => 'Чек не найден или требует сверки с кассой.']);
                return;
            }
            $view = \TbankFiscalDocuments::view($docs[$id]);
            if ($action === 'label') {
                $kind = $post['kind'] ?? '';
                if (!$view['editable'] || !is_string($kind) || ($kind !== '' && !array_key_exists($kind, \TbankFiscalDocuments::KINDS))
                    || ($post['previous_kind'] ?? null) !== $view['kind']) {
                    $this->sendJson(['success' => false, 'error' => 'Вид чека изменился или недоступен. Обновите заказ.']);
                    return;
                }
                $docs[$id]['kind'] = $kind;
                \TbankFiscalDocuments::save($this->db, $tx, $docs);
                $this->sendJson(['success' => true, 'document' => \TbankFiscalDocuments::view($docs[$id])]);
                return;
            }
            $email = trim((string)($orderInfo['email'] ?? ''));
            if ($view['url'] === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || ($post['expected_email'] ?? '') !== $email) {
                $this->sendJson(['success' => false, 'error' => 'Проверьте ссылку и актуальный e-mail в карточке заказа.']);
                return;
            }
            if ((int)($docs[$id]['mail_attempt'] ?? 0) > time() - 60) {
                $this->sendJson(['success' => false, 'error' => 'Письмо уже запрашивали. Повторная отправка доступна через минуту.']);
                return;
            }
            // Reserve before releasing the lock. A slow or uncertain SMTP result must not trigger an automatic retry.
            $docs[$id]['mail_attempt'] = time();
            \TbankFiscalDocuments::save($this->db, $tx, $docs);
        } catch (\Throwable $error) {
            $this->sendJson(['success' => false, 'error' => 'Не удалось сохранить данные чека. Обновите заказ и повторите действие.']);
            return;
        } finally {
            $model->releaseAdvisoryLock($lock);
        }
        try {
            $mail = $this->orderMail((int)$orderInfo['store_id'], (string)$orderInfo['store_name'], $email);
            $mail->setSubject('Кассовый чек по заказу №' . $orderId);
            $mail->setText("Здравствуйте!\n\n" . $view['title'] . ' по заказу №' . $orderId . ".\nОткрыть электронный чек:\n" . $view['url']);
            if ($mail->send() === false) throw new \RuntimeException('Mail transport declined');
        } catch (\Throwable $error) {
            $this->sendJson(['success' => false, 'error' => 'Почтовая служба не подтвердила отправку. Проверьте почту магазина перед повтором.']);
            return;
        }
        $this->sendJson(['success' => true, 'message' => 'Письмо передано почтовой службе для ' . $email . '.']);
    }

    private function orderMail(int $orderStoreId, string $storeName, string $toEmail)
    {
        $engine = (string)($this->getStoreConfigValue($orderStoreId, 'config_mail_engine', $this->config->get('config_mail_engine')) ?: 'mail');
        $mail = new \Mail($engine);
        $mail->parameter     = $this->getStoreConfigValue($orderStoreId, 'config_mail_parameter', $this->config->get('config_mail_parameter'));
        $mail->smtp_hostname = $this->getStoreConfigValue($orderStoreId, 'config_mail_smtp_hostname', $this->config->get('config_mail_smtp_hostname'));
        $mail->smtp_username = $this->getStoreConfigValue($orderStoreId, 'config_mail_smtp_username', $this->config->get('config_mail_smtp_username'));
        $mail->smtp_password = html_entity_decode((string)$this->getStoreConfigValue($orderStoreId, 'config_mail_smtp_password', $this->config->get('config_mail_smtp_password')), ENT_QUOTES, 'UTF-8');
        $mail->smtp_port     = $this->getStoreConfigValue($orderStoreId, 'config_mail_smtp_port', $this->config->get('config_mail_smtp_port'));
        $mail->smtp_timeout  = $this->getStoreConfigValue($orderStoreId, 'config_mail_smtp_timeout', $this->config->get('config_mail_smtp_timeout'));

        $mail->setTo($toEmail);
        $mail->setFrom((string)$this->getStoreConfigValue($orderStoreId, 'config_email', $this->config->get('config_email')));
        $mail->setSender($storeName !== '' ? $storeName : 'Интернет-магазин');
        return $mail;
    }

    private function getAllowedPayStatusIds(int $storeId = 0): array
    {
        if ($this->hasStoreSetting($storeId, 'payment_tbank_allowed_pay_statuses')) {
            $raw = $this->getStoreSettingValue($storeId, 'payment_tbank_allowed_pay_statuses', []);
            $out = [];
            if (is_array($raw)) {
                foreach ($raw as $id) {
                    $idInt = (int)$id;
                    if ($idInt > 0) {
                        $out[$idInt] = $idInt;
                    }
                }
            }
            return array_values($out);
        }

        $legacy = [
            (int)$this->getStoreSettingValue($storeId, 'payment_tbank_order_status_new', 0),
            (int)$this->getStoreSettingValue($storeId, 'payment_tbank_order_status_rejected', 0),
        ];
        $out = [];
        foreach ($legacy as $id) {
            if ($id > 0) {
                $out[$id] = $id;
            }
        }
        return array_values($out);
    }

    /**
     * AJAX POST: Create dedicated OpenCart order status "Оплата заморожена на карте" (26 chars <= VARCHAR(32))
     * for two-stage AUTHORIZED hold payments across all installed languages.
     */
    public function createHoldStatus(): void
    {
        if (!$this->requirePostAndPermission()) {
            return;
        }

        try {
            $this->load->model('extension/payment/tbank');
            $res = $this->model_extension_payment_tbank->ensureAuthorizedHoldStatus();
            $this->sendJson([
                'success'         => !empty($res['order_status_id']),
                'order_status_id' => (int)($res['order_status_id'] ?? 0),
                'name'            => (string)($res['name'] ?? 'Оплата заморожена на карте'),
                'created'         => !empty($res['created']),
            ]);
        } catch (\Throwable $e) {
            $this->sendJson([
                'success' => false,
                'error'   => 'Не удалось создать статус заказа: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * AJAX POST: Test TLS connection (incl. Минцифры CA) and API reachability.
     */
    public function testConnection(): void
    {
        if (!$this->requirePostAndPermission()) {
            return;
        }

        try {
            require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';

            $storeId = max(0, (int)($this->request->get['store_id'] ?? $this->request->post['store_id'] ?? 0));

            $gatewayErrors = $this->gatewayErrors($storeId, $this->request->post);
            if ($gatewayErrors) {
                $message = reset($gatewayErrors);
                $this->sendJson(['ok' => false, 'configuration_error' => $message, 'curl_error' => $message]);
                return;
            }

            $sslMode = (string)($this->request->post['payment_tbank_ssl_mode'] ?? $this->getStoreSettingValue($storeId, 'payment_tbank_ssl_mode', ''));
            if ($sslMode === 'custom_pem') {
                $customPem = (string)($this->request->post['payment_tbank_custom_pem_path'] ?? $this->getStoreSettingValue($storeId, 'payment_tbank_custom_pem_path', ''));
                if (TbankApi::validateCustomPemPath($customPem) === null) {
                    $this->sendJson([
                        'ok'         => false,
                        'curl_error' => 'Указанный путь к .pem/.crt файлу недоступен, находится вне разрешённых каталогов или не содержит X.509 сертификат.',
                    ]);
                    return;
                }
            }

            $api  = $this->createApiClient($this->request->post, $storeId);
            $json = $api->testConnection();
            $this->sendJson($json);
        } catch (\Throwable $e) {
            $this->sendJson([
                'ok'         => false,
                'curl_error' => 'Внутренняя ошибка PHP при проверке API: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * AJAX POST: Silent automatic first-run fetch & auto-renewal when certificate is missing or expiring.
     * Logs any failure into oc_tbank_log and tbank_acquiring.log so admin can inspect details in Debug Logs.
     */
    public function ensureCertificates(): void
    {
        if (!$this->requirePostAndPermission()) {
            return;
        }

        $this->load->model('extension/payment/tbank');
        $model = $this->model_extension_payment_tbank;
        $logCb = static function (string $level, string $method, array $context) use ($model): void {
            $model->addLog($level, $method, $context);
        };

        try {
            require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
            $result = TbankApi::ensureMincifryCertificates(false, $logCb);
            $this->sendJson($result);
        } catch (\Throwable $e) {
            if (class_exists('TbankApi')) {
                TbankApi::logCertEvent('ERROR', 'TLS_CERT_ENSURE_EXCEPTION', ['error' => $e->getMessage()], $logCb);
            }
            $this->sendJson([
                'success' => false,
                'error'   => 'Внутренняя ошибка PHP при проверке сертификатов: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * AJAX POST: Force download & merge official Russian Trusted Root CA + Sub CA PEM bundle.
     */
    public function updateCertificates(): void
    {
        if (!$this->requirePostAndPermission()) {
            return;
        }

        $this->load->model('extension/payment/tbank');
        $model = $this->model_extension_payment_tbank;
        $logCb = static function (string $level, string $method, array $context) use ($model): void {
            $model->addLog($level, $method, $context);
        };

        try {
            require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
            $result = TbankApi::refreshMincifryCertificates($logCb);
            $this->sendJson($result);
        } catch (\Throwable $e) {
            if (class_exists('TbankApi')) {
                TbankApi::logCertEvent('ERROR', 'TLS_CERT_UPDATE_EXCEPTION', ['error' => $e->getMessage()], $logCb);
            }
            $this->sendJson([
                'success' => false,
                'error'   => 'Внутренняя ошибка PHP при обновлении сертификатов: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * AJAX POST (multipart/form-data): Manual upload of .pem / .crt / .cer certificate file(s).
     */
    public function uploadCertificate(): void
    {
        if (!$this->requirePostAndPermission()) {
            return;
        }

        if (empty($this->request->files['certificate_files'])) {
            $this->sendJson(['success' => false, 'error' => 'Выберите один или несколько файлов сертификатов (.pem, .crt, .cer).']);
            return;
        }

        $filesInput = $this->request->files['certificate_files'];
        $names      = is_array($filesInput['name']) ? $filesInput['name'] : [$filesInput['name']];
        $tmpNames   = is_array($filesInput['tmp_name']) ? $filesInput['tmp_name'] : [$filesInput['tmp_name']];
        $errors     = is_array($filesInput['error']) ? $filesInput['error'] : [$filesInput['error']];
        $sizes      = is_array($filesInput['size']) ? $filesInput['size'] : [$filesInput['size']];

        if (count($names) > 4) {
            $this->sendJson(['success' => false, 'error' => 'Можно загрузить не более 4 файлов сертификатов за один раз.']);
            return;
        }

        $rawContents = [];
        foreach ($names as $i => $origName) {
            $errCode = (int)($errors[$i] ?? UPLOAD_ERR_NO_FILE);
            if ($errCode === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($errCode !== UPLOAD_ERR_OK) {
                $this->sendJson(['success' => false, 'error' => 'Ошибка загрузки файла (код PHP ' . $errCode . ').']);
                return;
            }

            $size = (int)($sizes[$i] ?? 0);
            if ($size <= 0 || $size > 524288) {
                $this->sendJson(['success' => false, 'error' => 'Размер файла сертификата должен быть от 1 байта до 512 КБ.']);
                return;
            }

            $ext = strtolower(pathinfo((string)$origName, PATHINFO_EXTENSION));
            if (!in_array($ext, ['pem', 'crt', 'cer'], true)) {
                $this->sendJson(['success' => false, 'error' => 'Допустимы только расширения .pem, .crt или .cer.']);
                return;
            }

            $tmpPath = (string)($tmpNames[$i] ?? '');
            if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
                $this->sendJson(['success' => false, 'error' => 'Некорректный временный файл загрузки.']);
                return;
            }

            $bytes = @file_get_contents($tmpPath);
            if ($bytes === false || $bytes === '') {
                $this->sendJson(['success' => false, 'error' => 'Не удалось прочитать содержимое загруженного сертификата.']);
                return;
            }
            $rawContents[] = $bytes;
        }

        if (empty($rawContents)) {
            $this->sendJson(['success' => false, 'error' => 'Не выбран ни один файл сертификата.']);
            return;
        }

        $this->load->model('extension/payment/tbank');
        $model = $this->model_extension_payment_tbank;
        $logCb = static function (string $level, string $method, array $context) use ($model): void {
            $model->addLog($level, $method, $context);
        };

        try {
            require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
            $result = TbankApi::saveUploadedCertificates($rawContents, $logCb);
            $this->sendJson($result);
        } catch (\Throwable $e) {
            if (class_exists('TbankApi')) {
                TbankApi::logCertEvent('ERROR', 'TLS_CERT_UPLOAD_EXCEPTION', ['error' => $e->getMessage()], $logCb);
            }
            $this->sendJson([
                'success' => false,
                'error'   => 'Внутренняя ошибка PHP при сохранении сертификата: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * AJAX POST: Return order line breakdown (discount-adjusted prices, tax classes, shipping)
     * and transaction state for the interactive Confirm / Refund / Closing Receipt modal.
     */
    public function markProductSearch(): void
    {
        if (!$this->requirePostAndPermission()) {
            return;
        }
        $q = trim((string)($this->request->post['q'] ?? ''));
        if (strlen($q) < 2 || strlen($q) > 160) {
            $this->sendJson(['rows' => []]);
            return;
        }
        $needle = $this->db->escape(strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']));
        $store = max(0, (int)($this->request->post['store_id'] ?? 0));
        $lang = (int)$this->config->get('config_language_id');
        $rows = $this->db->query("SELECT p.product_id,p.model,d.name FROM `" . DB_PREFIX . "product` p JOIN `" . DB_PREFIX
            . "product_description` d ON p.product_id=d.product_id AND d.language_id=" . $lang . " JOIN `" . DB_PREFIX
            . "product_to_store` ps ON ps.product_id=p.product_id AND ps.store_id=" . $store
            . " WHERE d.name LIKE '%" . $needle . "%' ESCAPE '!' OR p.model LIKE '" . $needle . "%' ESCAPE '!' OR p.sku LIKE '"
            . $needle . "%' ESCAPE '!' ORDER BY d.name,p.product_id LIMIT 12")->rows;
        $profileError = '';
        if ($rows) {
            try {
                require_once DIR_SYSTEM . 'library/tbank/TbankMarkingPolicy.php';
                $profile = \TbankMarkingPolicy::local($this->db, $store, 'payment_tbank_mark_profile', false);
                $products = array_map(static function (array $row): array {
                    return $row + ['order_product_id' => (int)$row['product_id']];
                }, $rows);
                $sources = [];
                $rules = \TbankMarkingPolicy::classify($this->db, $products, $profile, $sources);
                require_once DIR_SYSTEM . 'library/tbank/TbankCatalogGtins.php';
                $gtins = \TbankCatalogGtins::forOrder($this->db, $products);

                foreach ($rows as &$row) {
                    $row['mark_requirement'] = $rules[$row['product_id']] ?? 'unknown';
                    $row['mark_source'] = $sources[$row['product_id']] ?? '';
                    $identity = \TbankCatalogGtins::identity($gtins, (int)$row['product_id'],
                        !empty($profile['gtin_required']) && $row['mark_requirement'] === 'required');
                    $row['gtin'] = $identity['gtin'] ?? '';
                    $row['gtin_issue'] = $identity['problem'] ?? '';
                }
                unset($row);
            } catch (\RuntimeException $error) {
                $profileError = $error->getMessage();
            }
        }
        $this->sendJson(['rows' => $rows, 'profile_error' => $profileError]);
    }

    public function transactionItems(): void
    {
        if (!$this->requirePostAndPermission()) {
            return;
        }

        $paymentId = trim((string)($this->request->post['payment_id'] ?? ''));
        if (!preg_match('/^[0-9]{1,32}$/', $paymentId)) {
            $this->sendJson(['success' => false, 'error' => 'Некорректный идентификатор платежа PaymentId.']);
            return;
        }

        $this->load->model('extension/payment/tbank');
        $this->load->model('sale/order');
        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        if ($this->model_extension_payment_tbank->ensureClosingReceiptColumn() === false) {
            $this->sendJson(['success' => false, 'error' => TbankApi::HOLD_SCHEMA_MESSAGE]);
            return;
        }

        $tx = $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId);
        if (!$tx) {
            $this->sendJson(['success' => false, 'error' => 'Транзакция не найдена в базе данных.']);
            return;
        }

        $orderId         = (int)$tx['order_id'];
        $txStatus        = strtoupper((string)($tx['status'] ?? ''));
        $txAmount        = (int)$tx['amount'];
        if (($tx['pay_type'] ?? '') === 'T' && !TbankApi::hasHoldAccounting($tx)) {
            $this->sendJson(['success' => false, 'error' => TbankApi::HOLD_SCHEMA_MESSAGE]);
            return;
        }
        $confirmedKop    = (int)($tx['confirmed_amount'] ?? 0);
        $alreadyRefunded = TbankApi::cancelledAmount($tx, $txStatus);
        $effectiveBase   = ($confirmedKop > 0 && $confirmedKop <= $txAmount) ? $confirmedKop : $txAmount;
        $remainingKop    = max(0, $effectiveBase - $alreadyRefunded);
        $isHold          = in_array($txStatus, ['NEW', 'FORM_SHOWED', 'AUTHORIZED', 'PARTIAL_REVERSED'], true);

        if (($this->request->post['operation'] ?? '') === 'closing_receipt' && $txStatus === 'PARTIAL_REFUNDED') {
            require_once DIR_SYSTEM . 'library/tbank/TbankReceiptBuilder.php';
            $this->sendJson(['success' => false, 'error' => TbankReceiptBuilder::PARTIAL_REFUND_CLOSING_MESSAGE]);
            return;
        }

        $orderInfo    = $this->model_sale_order->getOrder($orderId) ?: [];
        $orderStoreId = (int)($orderInfo['store_id'] ?? 0);
        try {
            $rubRate = $this->resolveOrderBankRate($orderInfo, [], $orderStoreId, $tx);
        } catch (\RuntimeException $error) {
            $this->sendJson(['success' => false, 'error' => $error->getMessage()]);
            return;
        }
        $txAmountMode        = (string)($tx['amount_mode'] ?? 'full');
        $fullOrderKop        = (int)round((float)($orderInfo['total'] ?? 0) * $rubRate * 100);
        $isPartialPrepayment = in_array($txAmountMode, ['percent', 'fixed'], true)
            && $fullOrderKop > 0
            && $txAmount < $fullOrderKop;

        $builder   = $this->createReceiptBuilder([], $orderStoreId);
        $operation = (string)($this->request->post['operation'] ?? '');
        $comparison = null;
        $breakdown = $this->transactionBreakdown($tx, $builder, $rubRate, $operation === 'confirm' ? $orderInfo : [], $comparison);
        require_once DIR_SYSTEM . 'library/tbank/TbankRefundItems.php';
        $capture = null;
        $closingBasket = null;
        if ($operation === 'confirm') {
            $capture = $this->captureDetails($tx, $breakdown, $remainingKop, $orderStoreId, $comparison ?? ['changed' => true, 'available' => null, 'legacy' => true, 'key' => '']);
            $breakdown = $capture['available'] ?? $breakdown;
        } elseif ($operation === 'closing_receipt' || $operation === 'check_mark') {
            if (!empty($tx['capture_receipt_review'])) {
                $this->sendJson(['success' => false, 'error' => TbankReceiptBuilder::CAPTURE_REVIEW_MESSAGE]);
                return;
            }
            $closingBasket = \TbankRefundItems::capturedBasket($tx, $breakdown);
            $breakdown = $closingBasket ?? $breakdown;
        }
        $refundItemized = true;
        $fiscalEnabled = (bool)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_fiscal_enabled', false);
        $refund = null;
        if (($this->request->post['operation'] ?? '') === 'cancel') {
            $refund = $this->refundBreakdown($tx, $breakdown, $effectiveBase, $alreadyRefunded, $isHold, $fiscalEnabled);
            $refundItemized = $refund !== null && empty($tx['capture_receipt_review']);
            if ($refundItemized) {
                $breakdown = $refund['available'];
            } else {
                $breakdown['items'] = [];
                $breakdown['shipping']['available'] = false;
                $breakdown['fee']['available'] = false;
            }
        }

        $pm         = (string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_payment_method', 'full_prepayment') ?: 'full_prepayment');
        $source = $refund['source'] ?? json_decode((string)($tx['fiscal_receipt_json'] ?? ''), true);
        if (!empty($source['Items'][0]['PaymentMethod'])) {
            $pm = (string)$source['Items'][0]['PaymentMethod'];
            $isPartialPrepayment = !empty($source['partial_prepayment']);
        }
        $defaultVat = (string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_default_vat', 'vat105') ?: 'vat105');

        $savedConfRaw = trim((string)($tx['confirmed_items_json'] ?? ''));
        $savedConf    = $savedConfRaw !== '' ? json_decode($savedConfRaw, true) : null;
        if (is_array($savedConf)) {
            unset($savedConf['breakdown']);
            if (($savedConf['mode'] ?? '') === 'hold') {
                $savedConf = null;
            }
        } else {
            $savedConf = null;
        }
        $savedMarkRaw = trim((string)($tx['marking_data'] ?? ''));
        $savedMarking = $savedMarkRaw !== '' ? json_decode($savedMarkRaw, true) : null;
        if (!is_array($savedMarking)) {
            $savedMarking = [];
        }
        $refundedMarkRaw = trim((string)($tx['refunded_marking_data'] ?? ''));
        $refundedMarking = $refundedMarkRaw !== '' ? json_decode($refundedMarkRaw, true) : null;
        if (!is_array($refundedMarking)) {
            $refundedMarking = [];
        }
        $isPartialConfirmed = ($confirmedKop > 0 && $txAmount > 0 && $confirmedKop < $txAmount);
        $refundBlocked = '';
        if (($this->request->post['operation'] ?? '') === 'cancel') {
            $refundBlocked = $this->refundBlockReason($tx, $remainingKop, $isHold, $refundItemized, $fiscalEnabled, $orderStoreId);
        }
        $markingFlag   = (bool)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_marking_enabled', false);

        $strictMarking = false;
        $closingRows = null;
        $closingRowsTooMany = false;
        $markMode = 'scan';
        if ($operation === 'closing_receipt' || $operation === 'check_mark') {
            try {
                $strictMarking = ($source['FfdVersion'] ?? '') === '1.2' && (isset($source['marking_rules']) || $markingFlag);
                if ($strictMarking) {
                    $profile = $this->markProfile($orderStoreId);
                    $markMode = \TbankMarkingPolicy::mode($profile, $this->markRegistration($orderStoreId, $tx));
                    list($rules, $gtins, $requireGtin) = $this->markingContext($orderId, $profile, $source ?: []);
                    foreach ($breakdown['items'] as &$row) {
                        $row['mark_requirement'] = !empty($row['is_voucher']) ? 'plain' : ($rules[$row['order_product_id']] ?? 'unknown');
                        if (empty($row['is_voucher'])) {
                            $identity = \TbankCatalogGtins::identity($gtins, (int)$row['order_product_id'], $requireGtin);
                            $row['mark_gtin'] = $identity['gtin'] ?? '';
                            $row['mark_gtin_issue'] = $identity['problem'] ?? '';
                        }
                    }
                    unset($row);
                    if ($operation === 'closing_receipt' && !in_array('unknown', $rules, true)
                        && empty($source['partial_prepayment']) && $orderInfo) {
                        try {
                            $closingRows = $builder->previewClosingRows($orderInfo, $breakdown, $source, $rules);
                        } catch (\RuntimeException $error) {
                            $closingRowsTooMany = $error->getMessage() === TbankReceiptBuilder::ITEMS_LIMIT_MESSAGE;
                        }
                    }
                }
                if ($operation === 'check_mark') {
                    if ($markMode !== 'scan' || !$strictMarking || !$orderInfo || ($source['FfdVersion'] ?? '') !== '1.2' || $txStatus !== 'CONFIRMED' || !empty($tx['closing_receipt_sent'])) {
                        throw new \RuntimeException('Проверка недоступна для этого платежа. Обновите заказ и проверьте настройки маркировки.');
                    }
                    $this->checkScannedMark($profile, $paymentId, $breakdown['items']);
                    return;
                }
            } catch (\RuntimeException $e) {
                $this->sendJson(['success' => false, 'error' => $e->getMessage()]);
                return;
            }
        }

        $currSymbol = $this->resolveStoreBankCurrencySymbol($orderStoreId, $tx);

        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        $recStatusKey    = ($txStatus === 'NEW') ? 'payment_tbank_order_status_new' : TbankApi::getOrderStatusSettingKey($txStatus);
        $recTargetOcId   = $recStatusKey !== '' ? (int)$this->getStoreSettingValue($orderStoreId, $recStatusKey, 0) : 0;
        $recProcRaw      = $this->getStoreConfigValue($orderStoreId, 'config_processing_status', []);
        $recCompRaw      = $this->getStoreConfigValue($orderStoreId, 'config_complete_status', []);
        $recStockIds     = array_values(array_unique(array_filter(array_merge(
            is_array($recProcRaw) ? array_map('intval', $recProcRaw) : [],
            is_array($recCompRaw) ? array_map('intval', $recCompRaw) : []
        ))));
        if (empty($recStockIds)) {
            $recStockIds = [2, 5];
        }
        $recCompleteIds = is_array($recCompRaw) ? array_values(array_unique(array_filter(array_map('intval', $recCompRaw)))) : [];
        if (empty($recCompleteIds)) {
            $recCompleteIds = [5];
        }
        $recAffiliateAuto = (bool)$this->getStoreConfigValue($orderStoreId, 'config_affiliate_auto', false);
        $stockReconcile = $this->model_extension_payment_tbank->getStockReconcileSnapshot(
            $paymentId,
            $orderId,
            $recTargetOcId,
            $recStockIds,
            (string)($tx['order_sync_progress'] ?? ''),
            $txStatus,
            $recCompleteIds,
            $recAffiliateAuto
        );
        $statusNameMap = [];
        $this->load->model('localisation/order_status');
        foreach ($this->model_localisation_order_status->getOrderStatuses() as $osRow) {
            $statusNameMap[(int)$osRow['order_status_id']] = (string)$osRow['name'];
        }
        $curOcId    = (int)($stockReconcile['current_oc_status_id'] ?? ($orderInfo['order_status_id'] ?? 0));
        $targetOcId = (int)($stockReconcile['target_oc_status_id'] ?? $recTargetOcId);
        $stockReconcile['current_oc_status_name'] = $statusNameMap[$curOcId] ?? ($curOcId > 0 ? ('#' . $curOcId) : 'Не задан (0)');
        $stockReconcile['target_oc_status_name']  = $statusNameMap[$targetOcId] ?? ($targetOcId > 0 ? ('#' . $targetOcId) : 'Не изменять');
        $stockReconcile['reconcile_required']     = !empty($tx['reconcile_required']);
        $stockReconcile['can_reconcile']          = (
            strtolower(trim($txAmountMode)) !== 'unverified_webhook'
            && $txAmount > 0
            && in_array($txStatus, ['AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'REFUNDED', 'REVERSED', 'PARTIAL_REVERSED', 'REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED'], true)
        );

        require_once DIR_SYSTEM . 'library/tbank/TbankClosingReceipt.php';
        $this->sendJson([
            'success' => true,
            'currency_symbol' => $currSymbol,
            'transaction' => [
                'payment_id'            => (string)$tx['payment_id'],
                'order_id'              => $orderId,
                'status'                => $txStatus,
                'pay_type'              => (string)($tx['pay_type'] ?? 'O'),
                'amount_mode'           => $txAmountMode,
                'amount_kop'            => $txAmount,
                'confirmed_kop'         => $confirmedKop,
                'refunded_kop'          => (int)($tx['refunded_amount'] ?? 0),
                'released_kop'          => (int)($tx['released_amount'] ?? 0),
                'confirm_requires_items' => $capture !== null && $capture['requires_items'],
                'confirm_order_changed' => !empty($capture['order_changed']),
                'confirm_custom_allowed' => $capture !== null && !$capture['fiscal'],
                'confirm_blocked'       => $capture['blocked'] ?? '',
                'confirm_source'        => $capture['key'] ?? '',
                'closing_exact_items'   => $closingBasket !== null,
                'closing_row_limit'     => TbankReceiptBuilder::MAX_ITEMS,
                'closing_rows'          => $closingRows,
                'closing_rows_too_many' => $closingRowsTooMany,
                'capture_receipt_review' => !empty($tx['capture_receipt_review']),
                'refund_itemized'       => $refundItemized,
                'refund_custom_allowed' => !$isHold || (!$fiscalEnabled && in_array($txStatus, ['AUTHORIZED', 'PARTIAL_REVERSED'], true)),
                'refund_source'         => $refund['source_key'] ?? '',
                'refund_marked'         => !empty($refund['marked']),
                'refund_blocked'        => $refundBlocked,
                'remaining_kop'         => $remainingKop,
                'closing_cashbox_message' => ($tx['closing_receipt_state'] ?? '') === 'cashbox_missing' ? \TbankClosingReceipt::cashboxMessage($tx) : '',
                'closing_receipt_sent'  => !empty($tx['closing_receipt_sent']),
                'open_prepayment'       => empty($tx['closing_receipt_sent']) && TbankReceiptBuilder::recordedPrepayment($tx) === true,
                'reconcile_required'    => !empty($tx['reconcile_required']),
                'is_hold'               => $isHold,
                'is_partial_confirmed'  => $isPartialConfirmed,
                'is_partial_prepayment' => $isPartialPrepayment,
                'confirmed_items'       => $savedConf,
                'saved_marking'         => $savedMarking,
                'refunded_marking'      => $refundedMarking,
            ],
            'fiscal' => [
                'enabled'            => $fiscalEnabled,
                'payment_method'     => $pm,
                'is_prepayment'      => TbankReceiptBuilder::isPrepaymentMethod($pm),
                'default_vat'        => TbankReceiptBuilder::normalizeVatForMethod($defaultVat, $pm),
                'default_vat_direct' => TbankReceiptBuilder::toDirectVat($defaultVat),
                'strict_marking' => $strictMarking,
                'marking_mode' => $markMode,
                'marking_enabled'    => $fiscalEnabled && $strictMarking,
            ],
            'items'           => $breakdown['items'],
            'shipping'        => $breakdown['shipping'],
            'fee'             => $breakdown['fee'] ?? null,
            'discount_kop'    => $breakdown['discount_kop'],
            'paid_total_kop'  => $breakdown['paid_total_kop'],
            'stock_reconcile' => $stockReconcile,
        ]);
    }

    private function transactionBreakdown(array $tx, TbankReceiptBuilder $builder, float $rubRate, array $order = [], ?array &$comparison = null): array
    {
        $orderId = (int)$tx['order_id'];
        $products = $this->model_extension_payment_tbank->getOrderProductsWithTaxClass($orderId)
            ?: $this->model_sale_order->getOrderProducts($orderId);
        $totals = $this->model_sale_order->getOrderTotals($orderId);
        $vouchers = $this->model_extension_payment_tbank->getOrderVouchers($orderId);
        $fee = max(0, (int)($tx['fee_amount'] ?? 0));
        $mode = $tx['amount_mode'] ?? 'full';
        $withoutShipping = $mode === 'without_shipping';
        $held = json_decode((string)($tx['confirmed_items_json'] ?? ''), true);
        $hasSnapshot = ($held['mode'] ?? '') === 'hold' && is_array($held['breakdown']['items'] ?? null) && !empty($held['key']);
        $original = $hasSnapshot ? $held['breakdown'] :
            $builder->prepareOrderBreakdown($products, $totals, (int)$tx['amount'], $rubRate, $withoutShipping, $fee, $vouchers);
        if ($order) {
            require_once DIR_SYSTEM . 'library/tbank/TbankRefundItems.php';
            $key = \TbankRefundItems::orderKey($order, $products, $totals, $vouchers);
            $total = (int)round((float)$order['total'] * $rubRate * 100);
            if ($withoutShipping) {
                foreach ($totals as $row) {
                    if ($row['code'] === 'shipping') {
                        $total -= (int)round((float)$row['value'] * $rubRate * 100);
                    }
                }
            }
            $total += $fee;
            $ordinary = $mode === 'full' || $withoutShipping;
            $changed = $hasSnapshot ? !hash_equals((string)$held['key'], $key) : ($ordinary && $total !== (int)$tx['amount']);
            $comparison = ['changed' => $changed, 'legacy' => !$hasSnapshot, 'key' => $key, 'available' => null];
            if (!$hasSnapshot && !$changed) {
                $document = \TbankRefundItems::document($tx);
                $source = json_decode((string)$document, true);
                if (is_array($source)) {
                    try {
                        $builder->buildCapturedReceipt($order, $original, $original, $source);
                    } catch (\RuntimeException $error) {
                        $comparison['changed'] = true;
                    }
                }
            }
            if ($changed && $hasSnapshot && $ordinary && $total > 0) {
                $comparison['available'] = $builder->prepareOrderBreakdown($products, $totals, $total, $rubRate, $withoutShipping, $fee, $vouchers);
            }
        }
        return $original;
    }

    private function captureDetails(array $tx, array $original, int $remaining, int $storeId, array $comparison): array
    {
        require_once DIR_SYSTEM . 'library/tbank/TbankRefundItems.php';
        $document = \TbankRefundItems::document($tx);
        $fiscal = $document === null ? (bool)$this->getStoreSettingValue($storeId, 'payment_tbank_fiscal_enabled', false) : $document !== '';
        $available = \TbankRefundItems::heldBasket($tx, $original, $remaining);
        $unknown = $available === null;
        if ($comparison['changed'] && $comparison['available'] !== null) {
            $available = \TbankRefundItems::commonBasket($available ?? $original, $comparison['available']);
        }
        $blocked = '';
        if (!empty($tx['terminal_key']) && !hash_equals((string)$tx['terminal_key'], trim((string)$this->getStoreSettingValue($storeId, 'payment_tbank_terminal_key', '')))) {
            $blocked = 'Для списания выберите терминал исходного платежа.';
        } elseif (($tx['pay_type'] ?? '') !== 'T' || $remaining <= 0 || !in_array($tx['status'], ['AUTHORIZED', 'PARTIAL_REVERSED'], true)
            || ($tx['status'] === 'PARTIAL_REVERSED' && $remaining >= (int)$tx['amount'])
            || !empty($tx['reconcile_required']) || !empty($tx['capture_receipt_review']) || $document === 'unknown') {
            $blocked = 'Перед списанием сверьте статус, сумму холда и чек с Т-Банком.';
        }
        if ($blocked === '' && $comparison['changed'] && ($comparison['available'] === null || \TbankRefundItems::total($available) === 0)) {
            $blocked = 'После холдирования состав или стоимость заказа изменились. Проверьте заказ. Чтобы принять оплату за изменённый состав, отмените старый холд и создайте платёж на актуальную сумму.';
        }
        return ['available' => $available, 'fiscal' => $fiscal, 'blocked' => $blocked, 'document' => $document,
            'requires_items' => $comparison['changed'] || ($fiscal && ($unknown || $document === null))
                || ($comparison['legacy'] && $document === ''),
            'order_changed' => $comparison['changed'],
            'key' => hash('sha256', serialize([$remaining, $available ?? $original, $document, $comparison['key']]))];
    }

    private function refundBreakdown(array $tx, array $original, int $effectiveBase, int $refunded, bool $isHold, bool &$fiscalEnabled): ?array
    {
        require_once DIR_SYSTEM . 'library/tbank/TbankRefundItems.php';
        $kind = $isHold ? 'hold' : 'refund';
        $orderPaid = $original;
        if ($effectiveBase !== (int)$tx['amount']) {
            $orderPaid = \TbankRefundItems::capturedBasket($tx, $original);
        }
        $document = \TbankRefundItems::document($tx);
        $fiscalEnabled = !empty($tx['closing_receipt_sent']) || ($document === null ? $fiscalEnabled : $document !== '');
        if ($isHold && !in_array($tx['status'], ['AUTHORIZED', 'PARTIAL_REVERSED'], true)) {
            // Cancel in NEW ignores Amount and cancels the entire payment.
            return null;
        }
        if (!$isHold) {
            if ($fiscalEnabled) {
                $source = json_decode((string)$document, true);
                $paid = is_array($source) ? \TbankRefundItems::receiptBreakdown($source, $effectiveBase) : null;
                if ($paid === null) {
                    return null;
                }
                $key = hash('sha256', (string)$document);
                $kind = 'receipt:' . $key;
                $available = \TbankRefundItems::remaining($paid, $kind, $refunded, $tx['refund_balance_json'] ?? null);
                if ($available === null && $orderPaid !== null && $refunded > 0) {
                    $legacy = \TbankRefundItems::remaining($orderPaid, 'refund', $refunded, $tx['refund_balance_json'] ?? null);
                    if ($legacy !== null) {
                        $available = \TbankRefundItems::matchOrderBalance($paid, $orderPaid, $legacy);
                    }
                }
                if ($available === null) {
                    return null;
                }
                return ['paid' => $paid, 'available' => $available, 'kind' => $kind, 'source_key' => $key,
                    'source' => $source, 'marked' => (bool)array_filter(array_column($available['items'], 'mark_code'), 'strlen')];
            }
        }
        $paid = $orderPaid;
        if ($paid === null || \TbankRefundItems::total($paid) !== $effectiveBase) {
            return null;
        }
        $available = \TbankRefundItems::remaining($paid, $kind, $refunded, $tx['refund_balance_json'] ?? null);
        if ($available === null) {
            return null;
        }
        $breakdown = ['paid' => $paid, 'available' => $available, 'kind' => $kind];
        if ($isHold && $fiscalEnabled) {
            $source = json_decode((string)$document, true);
            if (!is_array($source) || \TbankRefundItems::receiptBreakdown($source, $effectiveBase) === null) {
                return null;
            }
            $breakdown['source'] = $source;
            $breakdown['source_key'] = hash('sha256', (string)$document);
        }
        return $breakdown;
    }

    private function refundBlockReason(array $tx, int $remainingKop, bool $isHold, bool $itemized, bool $fiscalEnabled, int $storeId, bool $custom = false): string
    {
        if (!empty($tx['terminal_key']) && !$this->storeSettings()->gatewayOptions($storeId, (string)$tx['terminal_key'])) {
            return 'Добавьте реквизиты терминала исходного платежа в настройках подключения.';
        }
        require_once DIR_SYSTEM . 'library/tbank/TbankClosingReceipt.php';
        if (\TbankClosingReceipt::canResolve($tx)) {
            return 'Перед возвратом сверьте результат отправки закрывающего чека в кассе.';
        }
        if ($remainingKop <= 0 || (!$isHold && !in_array(strtoupper((string)$tx['status']), ['CONFIRMED', 'PARTIAL_REFUNDED'], true))
            || !empty($tx['reconcile_required'])) {
            return 'По платежу нет доступной суммы для возврата или требуется сверка статуса с банком.';
        }
        if (!$itemized && !$isHold && $fiscalEnabled && ((int)($tx['refunded_amount'] ?? 0) > 0 || $custom || !empty($tx['closing_receipt_sent']))) {
            return 'Состав возврата нельзя восстановить по сохранённым данным. Для корректного чека сверьте позиции по документам предыдущих операций.';
        }
        return '';
    }

    /**
     * AJAX POST: Server-side search, bucket filtering & pagination for the Admin Transactions tab.
     */
    public function transactionList(): void
    {
        if (!$this->requirePostAndPermission()) {
            return;
        }

        $this->load->model('extension/payment/tbank');
        $this->model_extension_payment_tbank->ensureClosingReceiptColumn();

        $storeId      = max(0, (int)($this->request->get['store_id'] ?? $this->request->post['store_id'] ?? 0));
        $txStoreScope = trim((string)($this->request->post['tx_store_scope'] ?? 'current')) === 'all' ? 'all' : 'current';
        $bucket       = trim((string)($this->request->post['filter_bucket'] ?? 'all'));
        if (!in_array($bucket, ['all', 'hold', 'need_closing', 'fiscal_review', 'external_fiscal', 'reconcile', 'errors'], true)) {
            $bucket = 'all';
        }
        $queryStr       = trim((string)($this->request->post['filter_q'] ?? ''));
        $limit          = max(10, min(100, (int)($this->request->post['limit'] ?? 25)));
        $page           = max(1, (int)($this->request->post['page'] ?? 1));
        $canSendClosing = $this->isClosingReceiptAllowed($storeId);
        $filter = [
            'filter_bucket'    => $bucket,
            'filter_q'         => $queryStr,
            'filter_store_id'  => $txStoreScope === 'all' ? null : $storeId,
            'can_send_closing' => $txStoreScope === 'all' || $canSendClosing,
            'start'            => ($page - 1) * $limit,
            'limit'            => $limit,
        ];

        $total      = $this->model_extension_payment_tbank->getTransactionsTotal($filter);
        $totalPages = max(1, (int)ceil($total / $limit));
        if ($page > $totalPages) {
            $page = $totalPages;
            $filter['start'] = ($page - 1) * $limit;
        }
        $rows = $this->model_extension_payment_tbank->getTransactions($filter);

        $this->sendJson([
            'success'                  => true,
            'transactions'             => $this->enrichTransactionsForUi($rows, $canSendClosing),
            'total'                    => $total,
            'page'                     => $page,
            'limit'                    => $limit,
            'total_pages'              => $totalPages,
            'can_send_closing_receipt' => $canSendClosing,
        ]);
    }

    /**
     * AJAX POST: Execute Confirm (capture), Cancel/Refund (full, itemized partial, or custom), GetState, or SendClosingReceipt.
     */
    public function transactionAction(): void
    {
        if (!$this->requirePostAndPermission()) {
            return;
        }

        $this->load->model('extension/payment/tbank');

        $action    = trim((string)($this->request->post['action'] ?? ''));
        $paymentId = trim((string)($this->request->post['payment_id'] ?? ''));
        $mode      = trim((string)($this->request->post['mode'] ?? ''));

        if (!in_array($action, ['confirm', 'cancel', 'sync', 'closing_receipt', 'resolve_closing_receipt', 'reconcile_order'], true)) {
            $this->sendJson(['Success' => false, 'error' => 'Недопустимое действие операции.']);
            return;
        }

        if (!preg_match('/^[0-9]{1,32}$/', $paymentId)) {
            $this->sendJson(['Success' => false, 'error' => 'Некорректный идентификатор платежа PaymentId.']);
            return;
        }

        $rawAmount = trim((string)($this->request->post['amount_rub'] ?? ''));
        $amountKop = null;
        if ($rawAmount !== '') {
            $normalized = str_replace([' ', ','], ['', '.'], $rawAmount);
            if (!is_numeric($normalized) || (float)$normalized <= 0) {
                $this->sendJson(['Success' => false, 'error' => 'Укажите положительную сумму в рублях (например: 1500.50).']);
                return;
            }
            $amountKop = (int)round((float)$normalized * 100);
        }

        if (!in_array($mode, ['full', 'items', 'custom'], true)) {
            $mode = ($amountKop !== null) ? 'custom' : 'full';
        }

        $selectedQtyMap  = [];
        $includeShipping = false;
        $includeFee      = false;
        if ($mode === 'items') {
            $rawSel  = (string)($this->request->post['selected_items'] ?? '');
            $decoded = json_decode(html_entity_decode($rawSel, ENT_QUOTES, 'UTF-8'), true);
            if (!is_array($decoded)) {
                $this->sendJson(['Success' => false, 'error' => 'Некорректный формат выбранных позиций заказа.']);
                return;
            }
            $rows = $decoded['items'] ?? [];
            if (!is_array($rows)) {
                $this->sendJson(['Success' => false, 'error' => 'Не удалось прочитать список выбранных позиций.']);
                return;
            }
            foreach ($rows as $row) {
                $id = $row['order_product_id'] ?? '';
                $quantity = $row['quantity'] ?? null;
                if ((!is_int($id) && !is_string($id)) || !ctype_digit((string)$id) || (int)$id <= 0
                    || !is_numeric($quantity) || !is_finite((float)$quantity) || (float)$quantity <= 0.0001
                    || isset($selectedQtyMap[(int)$id])) {
                    $this->sendJson(['Success' => false, 'error' => 'Проверьте выбранные позиции и количество. Каждая строка должна быть указана один раз.']);
                    return;
                }
                $selectedQtyMap[(int)$id] = (float)$quantity;
            }
            $includeShipping = !empty($decoded['include_shipping']);
            $includeFee      = !empty($decoded['include_fee']);
            if (empty($selectedQtyMap) && !$includeShipping && !$includeFee) {
                $this->sendJson(['Success' => false, 'error' => 'Выберите хотя бы одну позицию заказа, доставку или комиссию.']);
                return;
            }
        } elseif ($mode === 'custom' && ($action === 'confirm' || $action === 'cancel') && ($amountKop === null || $amountKop <= 0)) {
            $this->sendJson(['Success' => false, 'error' => 'Укажите положительную сумму в рублях.']);
            return;
        }

        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        if ($this->model_extension_payment_tbank->ensureClosingReceiptColumn() === false) {
            $this->sendJson(['Success' => false, 'error' => TbankApi::HOLD_SCHEMA_MESSAGE]);
            return;
        }

        // Serialize admin Confirm / Cancel / Sync / ClosingReceipt with concurrent T-Bank webhooks & cron
        $lockName = 'tbank_wh_' . substr($paymentId, 0, 32);
        $locked   = $this->model_extension_payment_tbank->acquireAdvisoryLock($lockName, 5);
        if (!$locked) {
            $this->sendJson(['Success' => false, 'error' => 'По этому платежу прямо сейчас выполняется другая операция (вебхук или запрос менеджера). Повторите через пару секунд.']);
            return;
        }

        try {
            $tx = $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId);
            if (!$tx) {
                $this->sendJson(['Success' => false, 'error' => 'Транзакция не найдена в базе данных.']);
                return;
            }

            $txStatus        = strtoupper((string)($tx['status'] ?? ''));
            $txAmount        = (int)$tx['amount'];
            $txFeeKop        = max(0, (int)($tx['fee_amount'] ?? 0));
            $txExclShp       = ((string)($tx['amount_mode'] ?? 'full') === 'without_shipping');
            $confirmedKop    = (int)($tx['confirmed_amount'] ?? 0);
            $alreadyRefunded = TbankApi::cancelledAmount($tx, $txStatus);
            $effectiveBase   = ($confirmedKop > 0 && $confirmedKop <= $txAmount) ? $confirmedKop : $txAmount;
            $remainingKop    = max(0, $effectiveBase - $alreadyRefunded);

            if (($tx['pay_type'] ?? '') === 'T' && !TbankApi::hasHoldAccounting($tx)) {
                $this->sendJson(['Success' => false, 'error' => TbankApi::HOLD_SCHEMA_MESSAGE]);
                return;
            }

            if ($amountKop !== null && $amountKop > $txAmount) {
                $this->sendJson(['Success' => false, 'error' => 'Сумма операции не может превышать исходную сумму транзакции.']);
                return;
            }

            $this->load->model('sale/order');
            $orderInfoForStore = $this->model_sale_order->getOrder((int)$tx['order_id']);
            $orderStoreId      = (int)($orderInfoForStore['store_id'] ?? 0);

            $api = in_array($action, ['resolve_closing_receipt', 'reconcile_order'], true) ? null : $this->createApiClient([], $orderStoreId, (string)$tx['terminal_key']);

            switch ($action) {
                case 'resolve_closing_receipt':
                    require_once DIR_SYSTEM . 'library/tbank/TbankClosingReceipt.php';
                    $attempt = (string)($this->request->post['receipt_attempt'] ?? '');
                    $outcome = (string)($this->request->post['receipt_outcome'] ?? '');
                    if (!\TbankClosingReceipt::resolve($this->db, $tx, $attempt, $outcome)) {
                        $this->sendJson(['Success' => false, 'error' => 'Эта попытка уже обработана или устарела. Обновите карточку заказа.']);
                        return;
                    }
                    $note = $outcome === 'found'
                        ? 'Менеджер сверил закрывающий чек с кассой и подтвердил его выдачу.'
                        : 'Менеджер подтвердил по данным кассы отсутствие чека и запроса в очереди.';
                    $this->model_extension_payment_tbank->addSilentOrderHistoryNote((int)$tx['order_id'], $note);
                    $this->model_extension_payment_tbank->addLog('INFO', 'SendClosingReceipt:Reconciled', [
                        'outcome' => $outcome,
                        'user_id' => (int)$this->user->getId(),
                    ], (int)$tx['order_id'], $paymentId);
                    $this->sendJson(['Success' => true]);
                    return;

                case 'confirm':
                    if (!in_array($txStatus, ['AUTHORIZED', 'PARTIAL_REVERSED'], true)) {
                        $this->sendJson(['Success' => false, 'error' => 'Подтверждение (Confirm) доступно только для платежей в холде (текущий статус: ' . $txStatus . ').']);
                        return;
                    }
                    if ($remainingKop <= 0) {
                        $this->sendJson(['Success' => false, 'error' => 'По данному холду не осталось доступной суммы для списания.']);
                        return;
                    }

                    if (!$orderInfoForStore) {
                        throw new \RuntimeException('Для списания не найден заказ, связанный с холдом.');
                    }
                    $builder = $this->createReceiptBuilder([], $orderStoreId);
                    $rate = $this->resolveOrderBankRate($orderInfoForStore, [], $orderStoreId, $tx);
                    $comparison = null;
                    $original = $this->transactionBreakdown($tx, $builder, $rate, $orderInfoForStore, $comparison);
                    $capture = $this->captureDetails($tx, $original, $remainingKop, $orderStoreId, $comparison);
                    if ($capture['blocked'] !== '') {
                        throw new \RuntimeException($capture['blocked']);
                    }
                    $expected = $this->request->post['expected_remaining_kop'] ?? null;
                    $sourceKey = (string)($this->request->post['confirm_source'] ?? '');
                    if ((($expected !== null || $remainingKop < $txAmount) && (string)$expected !== (string)$remainingKop)
                        || ($sourceKey !== '' && !hash_equals($capture['key'], $sourceKey))) {
                        throw new \RuntimeException('Состав или сумма холда изменились. Откройте списание заново.');
                    }
                    $available = $capture['available'];
                    $selected = $available;
                    $receipt = null;
                    $targetKop = $mode === 'custom' ? (int)$amountKop : $remainingKop;
                    if ($mode === 'items') {
                        if ($capture['requires_items'] && (string)($this->request->post['confirm_composition_verified'] ?? '') !== '1') {
                            throw new \RuntimeException('Сверьте остаток с фактически продаваемыми позициями и подтвердите выбор.');
                        }
                        $selected = \TbankRefundItems::select($available ?? $original, $selectedQtyMap, $includeShipping, $includeFee);
                        if ($selected === null) {
                            throw new \RuntimeException('Выбранная позиция, количество или доставка уже недоступны. Откройте списание заново.');
                        }
                        $targetKop = \TbankRefundItems::total($selected);
                    } elseif ($capture['requires_items'] || ($capture['fiscal'] && $targetKop !== $remainingKop)) {
                        throw new \RuntimeException('Для верного чека списания выберите фактически продаваемые позиции.');
                    }
                    if ($targetKop <= 0 || $targetKop > $remainingKop) {
                        throw new \RuntimeException('Сумма списания превышает доступный остаток холда.');
                    }
                    $confirmedItemsJson = '';
                    if ($targetKop < $txAmount) {
                        if ($selected !== null && \TbankRefundItems::total($selected) === $targetKop) {
                            $confirmedItemsJson = \TbankRefundItems::captureSnapshot($selected);
                        } else {
                            $confirmedItemsJson = (string)json_encode(['mode' => 'custom', 'amount_kop' => $targetKop]);
                        }
                    }
                    if ($capture['fiscal']) {
                        $document = $capture['document'];
                        $source = $document === null ? null : json_decode($document, true);
                        if ($document !== null && !is_array($source)) {
                            throw new \RuntimeException('Не удалось прочитать состав исходного чека.');
                        }
                        $receipt = $mode !== 'items' && $targetKop === $txAmount && $source !== null
                            ? $builder->fullCaptureReceipt($source, $orderInfoForStore, $targetKop)
                            : $builder->buildCapturedReceipt($orderInfoForStore, $original, $selected, $source);
                    }

                    require_once DIR_SYSTEM . 'library/tbank/TbankHoldCapture.php';
                    $res = \TbankHoldCapture::submit($this->model_extension_payment_tbank, $api, $tx, $targetKop, $receipt, $confirmedItemsJson);
                    if (!empty($res['Success'])) {
                        $newStatus = 'CONFIRMED';
                        $this->syncOrderStatusFromAdmin(
                            (int)$tx['order_id'],
                            $newStatus,
                            $paymentId,
                            $targetKop,
                            ($targetKop < $txAmount) ? 'Частичное подтверждение холда (Confirm)' : 'Подтверждение списания (Confirm)',
                            $orderStoreId,
                            $newStatus . ':' . $targetKop . ':0',
                            (string)($tx['order_sync_progress'] ?? '')
                        );
                        $this->model_extension_payment_tbank->markOrderSyncCompleted($paymentId, $newStatus, $targetKop, 0);
                    }
                    $this->sendJson($res);
                    return;

                case 'cancel':
                    $expectedRemaining = $this->request->post['expected_remaining_kop'] ?? null;
                    if ($expectedRemaining !== null && (string)$expectedRemaining !== (string)$remainingKop) {
                        $this->sendJson(['Success' => false, 'error' => 'Остаток платежа изменился. Откройте окно возврата заново.']);
                        return;
                    }

                    $isHoldOrPreAuth = in_array($txStatus, ['NEW', 'FORM_SHOWED', 'AUTHORIZED', 'PARTIAL_REVERSED'], true);
                    $isClosingSent   = !empty($tx['closing_receipt_sent']);
                    $fiscalEnabled = (bool)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_fiscal_enabled', false);
                    $builder = $this->createReceiptBuilder([], $orderStoreId);
                    $rate = $this->resolveOrderBankRate($orderInfoForStore ?: [], [], $orderStoreId, $tx);
                    $refund = $this->refundBreakdown(
                        $tx, $this->transactionBreakdown($tx, $builder, $rate), $effectiveBase, $alreadyRefunded, $isHoldOrPreAuth, $fiscalEnabled
                    );
                    if (!empty($tx['capture_receipt_review']) && ($mode !== 'full' || $alreadyRefunded !== 0 || $isClosingSent)) {
                        throw new \RuntimeException(TbankReceiptBuilder::CAPTURE_REVIEW_MESSAGE);
                    }
                    if ($mode !== 'full' && in_array($txStatus, ['NEW', 'FORM_SHOWED'], true)) {
                        throw new \RuntimeException('До авторизации можно отменить только весь платёж.');
                    }
                    if ($mode === 'custom' && $isHoldOrPreAuth && $fiscalEnabled) {
                        throw new \RuntimeException('Для частичной отмены холда выберите позиции исходного чека. Также доступна полная отмена остатка.');
                    }
                    $selectedRefund = null;
                    $refundBlocked = $this->refundBlockReason($tx, $remainingKop, $isHoldOrPreAuth, $refund !== null, $fiscalEnabled, $orderStoreId, $mode === 'custom');
                    if ($refundBlocked !== '') {
                        $this->sendJson(['Success' => false, 'error' => $refundBlocked]);
                        return;
                    }

                    $sourceKey = $refund['source_key'] ?? '';
                    $submittedSource = (string)($this->request->post['refund_source'] ?? '');
                    if (($mode === 'items' || $submittedSource !== '') && !hash_equals($sourceKey, $submittedSource)) {
                        $this->sendJson(['Success' => false, 'error' => 'Состав чека изменился. Откройте окно возврата заново.']);
                        return;
                    }
                    $receipt = null;
                    $targetKop = $mode === 'custom' ? $amountKop : $remainingKop;
                    if ($mode === 'items') {
                        $selectedRefund = $refund === null ? null : \TbankRefundItems::select($refund['available'], $selectedQtyMap, $includeShipping, $includeFee);
                        if ($selectedRefund === null || (!empty($this->request->post['marking_json']) && $this->request->post['marking_json'] !== '{}')) {
                            $this->sendJson(['Success' => false, 'error' => 'Выбранные позиции или коды маркировки недоступны. Откройте окно возврата заново.']);
                            return;
                        }
                        $targetKop = \TbankRefundItems::total($selectedRefund);
                    } elseif ($mode === 'full' && $refund !== null) {
                        $selectedRefund = $refund['available'];
                    }
                    if ($targetKop <= 0 || $targetKop > $remainingKop) {
                        $this->sendJson(['Success' => false, 'error' => 'Сумма возврата должна быть положительной и укладываться в остаток платежа.']);
                        return;
                    }
                    if ($mode === 'custom' && !empty($refund['marked'])) {
                        $this->sendJson(['Success' => false, 'error' => 'Для возврата маркированного товара выберите строки с его кодами.']);
                        return;
                    }
                    $mirror = $alreadyRefunded === 0 && $targetKop === $effectiveBase && !$isClosingSent;
                    // When Amount is omitted, Cancel uses the original Init amount.
                    $apiAmountKop = $mirror && $targetKop === $txAmount ? null : $targetKop;
                    $returnedMarkNow = [];
                    if ($isHoldOrPreAuth && $fiscalEnabled && $targetKop < $remainingKop) {
                        if ($selectedRefund === null || empty($refund['source'])) {
                            throw new \RuntimeException('Для частичной отмены нужны позиции исходного чека. Сверьте состав в кассе.');
                        }
                        $receipt = $builder->buildCapturedReceipt($orderInfoForStore ?: [], $refund['paid'], $selectedRefund, $refund['source']);
                    }
                    if (!$isHoldOrPreAuth && $fiscalEnabled && !$mirror) {
                        if (empty($refund['source'])) {
                            $this->sendJson(['Success' => false, 'error' => 'Для возврата требуется исходный состав фискального чека.']);
                            return;
                        }
                        $allocation = [];
                        $receipt = $builder->buildRefundFromSource($refund['source'], $selectedRefund ?? $refund['available'], $orderInfoForStore ?: [], $targetKop, $allocation);
                        if ($mode === 'custom') {
                            $selectedRefund = $refund['available'];
                            foreach ($selectedRefund['items'] as &$row) {
                                $allocated = $allocation[$row['order_product_id']];
                                $left = $row['line_total_kop'] - $allocated;
                                $quantity = (float)$row['quantity'];
                                if ($left < 0 || ($left > 0 && floor($quantity) === $quantity && $left < $quantity)) {
                                    throw new \RuntimeException('После компенсации остаток позиции слишком мал для указанного количества. Выберите позиции или измените сумму.');
                                }
                                $row['quantity'] = 0;
                                $row['line_total_kop'] = $allocated;
                            }
                            unset($row);
                        }
                        $returnedCodes = array_column(array_column($receipt['Items'], 'MarkCode'), 'Value');
                        $savedMarks = json_decode((string)($tx['marking_data'] ?? ''), true);
                        foreach ((array)$savedMarks as $id => $entry) {
                            $codes = array_values(array_intersect($entry['codes'] ?? [], $returnedCodes));
                            if ($codes) {
                                $returnedMarkNow[$id] = ['codes' => $codes];
                            }
                        }
                    }

                    $requestId = TbankApi::cancellationRequestId($paymentId, $isHoldOrPreAuth, $alreadyRefunded, $targetKop, $receipt);
                    $this->model_extension_payment_tbank->updateTransaction($paymentId, ['reconcile_required' => 1]);
                    $res = $api->cancel($paymentId, $apiAmountKop, $receipt, $requestId);
                    $uncertain = !empty($res['_transport_error']) || ($res['ErrorCode'] ?? '') === 'INVALID_JSON'
                        || (isset($res['PaymentId']) && (string)$res['PaymentId'] !== $paymentId)
                        || (isset($res['TerminalKey']) && (string)$res['TerminalKey'] !== (string)$tx['terminal_key'])
                        || !is_bool($res['Success'] ?? null)
                        || ($res['Success'] ? (empty($res['Status']) || (string)($res['ErrorCode'] ?? '0') !== '0')
                            : (!isset($res['ErrorCode']) || (string)$res['ErrorCode'] === '0'));
                    if ($uncertain) {
                        $this->model_extension_payment_tbank->updateTransaction($paymentId, ['reconcile_required' => 1]);
                        $this->sendJson(['Success' => false, 'error' => 'Банк не подтвердил результат по этому платежу. Перед повтором выполните сверку.']);
                        return;
                    }
                    if ($res['Success'] === false) {
                        $this->model_extension_payment_tbank->updateTransaction($paymentId, ['reconcile_required' => 0]);
                    }
                    if (!empty($res['Success'])) {
                        $rawBankStatus = strtoupper(trim((string)($res['Status'] ?? ($isHoldOrPreAuth ? 'REVERSED' : 'REFUNDED'))));

                        $expectedStatuses = $isHoldOrPreAuth ? ['REVERSED', 'PARTIAL_REVERSED'] : ['REFUNDED', 'PARTIAL_REFUNDED'];
                        if (in_array($txStatus, ['NEW', 'FORM_SHOWED'], true)) {
                            $expectedStatuses[] = 'CANCELED';
                        }
                        if (!in_array($rawBankStatus, $expectedStatuses, true)) {
                            $this->model_extension_payment_tbank->updateTransaction($paymentId, ['reconcile_required' => 1]);
                            $this->sendJson(['Success' => false, 'error' => 'Банк ещё не подтвердил результат этой операции. Сверьте статус и остаток перед повтором.']);
                            return;
                        }

                        // Re-read latest DB state inside lock
                        $freshTx       = $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId) ?: $tx;
                        $prevRefunded  = TbankApi::cancelledAmount($freshTx, $txStatus);
                        $prevPending   = max(0, (int)($freshTx['admin_refunded_pending'] ?? 0));
                        $freshConfKop  = max(0, (int)($freshTx['confirmed_amount'] ?? $confirmedKop));
                        $bankNewAmtKop = (isset($res['NewAmount']) && is_numeric($res['NewAmount'])) ? max(0, (int)$res['NewAmount']) : null;

                        $isRefundOrReversalStatus = in_array($rawBankStatus, ['REFUNDED', 'REVERSED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED'], true);

                        $newStatus      = $rawBankStatus;
                        $finalRefunded  = $prevRefunded;
                        $holdOrderSync  = false;
                        $conflictReason = '';
                        $addedNow       = 0;
                        $rec            = null;
                        $stateVerify    = null;

                        if ($isRefundOrReversalStatus) {
                            // Cross-check via GetState whenever bank returns full REFUNDED/REVERSED while NewAmount > 0 or requested partial < remaining
                            $isContradictoryFull = (
                                in_array($rawBankStatus, ['REFUNDED', 'REVERSED'], true)
                                && (
                                    ($bankNewAmtKop !== null && $bankNewAmtKop > 0)
                                    || ($targetKop > 0 && $targetKop < $effectiveBase)
                                )
                            );
                            if ($isContradictoryFull) {
                                $stateVerify = $api->getState($paymentId);
                            }

                            $rec = TbankApi::reconcileRefundState(
                                $rawBankStatus,
                                $effectiveBase,
                                $prevRefunded,
                                $bankNewAmtKop,
                                $targetKop > 0 ? $targetKop : null,
                                $stateVerify
                            );

                            $newStatus      = (string)$rec['status'];
                            $finalRefunded  = (int)$rec['refunded_amount'];
                            $holdOrderSync  = !empty($rec['hold_order_sync']);
                            $conflictReason = (string)($rec['reason'] ?? '');
                            $addedNow       = max(0, $finalRefunded - $prevRefunded);
                        }

                        $updateData = [
                            'status'          => $newStatus,
                            TbankApi::cancellationColumn($txStatus) => $finalRefunded,
                        ];

                        if ($isRefundOrReversalStatus) {
                            if (in_array($newStatus, ['PARTIAL_REFUNDED', 'PARTIAL_REVERSED'], true) && $addedNow > 0 && !$holdOrderSync) {
                                // Mark delta as pending so upcoming T-Bank PARTIAL_* webhook does not double-count it
                                $updateData['admin_refunded_pending'] = min($effectiveBase, $prevPending + $addedNow);
                            } elseif (in_array($newStatus, ['REFUNDED', 'REVERSED'], true)) {
                                $updateData['admin_refunded_pending'] = 0;
                            }
                            if ($holdOrderSync) {
                                $updateData['reconcile_required'] = 1;
                            }
                        } elseif ($newStatus === 'CANCELED') {
                            // Unpaid payment canceled before capture — never treat as refund or touch refunded_amount
                            $updateData['admin_refunded_pending'] = 0;
                        }

                        $confirmedRefund = $isRefundOrReversalStatus && !empty($res['Status']) && empty($rec['needs_reconcile'])
                            && $addedNow === $targetKop && $addedNow > 0;
                        if ($confirmedRefund && $selectedRefund !== null) {
                            $updateData['refund_balance_json'] = \TbankRefundItems::record(
                                $refund['paid'], $refund['kind'], $refund['available'], $selectedRefund, $finalRefunded
                            );
                        }
                        if ($confirmedRefund && !empty($returnedMarkNow)) {
                            $refundedMarkingMap = json_decode((string)($tx['refunded_marking_data'] ?? ''), true);
                            $mergedReturned = $this->mergeReturnedMarking((array)$refundedMarkingMap, $returnedMarkNow);
                            $updateData['refunded_marking_data'] = (string)json_encode($mergedReturned, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        }

                        $this->model_extension_payment_tbank->updateTransaction($paymentId, $updateData);

                        if (is_array($rec) && !empty($rec['conflict'])) {
                            $this->model_extension_payment_tbank->addLog('WARNING', 'ADMIN_REFUND_STATUS_CONFLICT', [
                                'payment_id'      => $paymentId,
                                'order_id'        => (int)$tx['order_id'],
                                'requested_kop'   => $targetKop,
                                'bank_status'     => $rawBankStatus,
                                'bank_new_amount' => $bankNewAmtKop,
                                'get_state'       => $stateVerify,
                                'reconciled_to'   => $newStatus,
                                'refunded_amount' => $finalRefunded,
                                'remaining_kop'   => (int)$rec['remaining_amount'],
                                'reason'          => $conflictReason,
                            ], (int)$tx['order_id'], $paymentId);
                            $res['reconciled_status']  = $newStatus;
                            $res['reconcile_required'] = $holdOrderSync;
                            $res['conflict_warning']   = $conflictReason;
                        }

                        if ($holdOrderSync) {
                            // Do not switch order status or mark order_sync_* completed on contradictory bank response; log review note once
                            if (!$this->model_extension_payment_tbank->hasOrderHistoryWithMarker((int)$tx['order_id'], $paymentId, 'требуется сверка возврата')) {
                                $this->model_extension_payment_tbank->addSilentOrderHistoryNote(
                                    (int)$tx['order_id'],
                                    'Т-Банк (админка, требуется сверка возврата · PaymentId #' . $paymentId . '): ' . $conflictReason
                                );
                            }
                        } else {
                            $actionLabel = ($newStatus === 'CANCELED')
                                ? 'Отмена неоплаченного платежа (Cancel)'
                                : ($isHoldOrPreAuth ? 'Отмена холда (Cancel)' : 'Возврат средств (Cancel)');
                            $this->syncOrderStatusFromAdmin(
                                (int)$tx['order_id'],
                                $newStatus,
                                $paymentId,
                                $newStatus === 'CANCELED' ? $txAmount : ($addedNow > 0 ? $addedNow : $targetKop),
                                $actionLabel,
                                $orderStoreId,
                                $newStatus . ':' . $freshConfKop . ':' . $finalRefunded,
                                (string)($tx['order_sync_progress'] ?? '')
                            );
                            $this->model_extension_payment_tbank->markOrderSyncCompleted($paymentId, $newStatus, $freshConfKop, $finalRefunded);
                        }
                    }
                    $this->sendJson($res);
                    return;

                case 'sync':
                    $res = $api->getState($paymentId);
                    if (!empty($res['Success']) && !empty($res['Status'])) {
                        $rawBankStatus  = strtoupper(trim((string)$res['Status']));
                        $newStatus      = $rawBankStatus;
                        $stateAmount    = TbankApi::extractGatewayAmountKop($res);
                        $nextConfirmed  = $confirmedKop;
                        $nextRefunded   = TbankApi::cancelledAmount($tx, $rawBankStatus);
                        $holdOrderSync  = false;
                        $conflictReason = '';
                        $prevReconcile  = !empty($tx['reconcile_required']) ? 1 : 0;
                        $txAmountModeRow = strtolower(trim((string)($tx['amount_mode'] ?? 'full')));
                        $isUnverifiedTx  = ($txAmountModeRow === 'unverified_webhook' || $txAmount <= 0);

                        $upd = [
                            'status'     => $newStatus,
                            'error_code' => (string)($res['ErrorCode'] ?? '0'),
                        ];
                        if ($isUnverifiedTx) {
                            $holdOrderSync  = true;
                            $conflictReason = 'Транзакция создана без локальной попытки Init (ожидаемая сумма не зафиксирована). Подтвердите сумму в ЛК Т-Бизнес и обновите заказ вручную.';
                            $upd['status']             = ($txStatus !== '' ? $txStatus : 'NEW');
                            $upd['reconcile_required'] = 1;
                            $this->model_extension_payment_tbank->addLog('WARNING', 'ADMIN_SYNC_UNVERIFIED_TX', [
                                'payment_id'  => $paymentId,
                                'order_id'    => (int)$tx['order_id'],
                                'bank_status' => $rawBankStatus,
                                'bank_amount' => $stateAmount,
                                'reason'      => 'unverified_webhook_no_saved_attempt',
                            ], (int)$tx['order_id'], $paymentId);
                            $res['reconcile_required'] = true;
                            $res['conflict_warning']   = $conflictReason;
                        } elseif (in_array($newStatus, ['AUTHORIZED', 'CONFIRMED'], true)) {
                            $amtCheck = TbankApi::validateTransactionAmount($tx, $newStatus, $stateAmount);
                            if (empty($amtCheck['ok'])) {
                                $holdOrderSync = true;
                                $isMissingAmt  = (($amtCheck['code'] ?? '') !== 'mismatch');
                                $conflictReason = $isMissingAmt
                                    ? 'Ответ GetState не содержит подтверждённую положительную сумму (Amount). Статус заказа не изменён — требуется сверка.'
                                    : ('Сумма ответа GetState (' . number_format(((int)$stateAmount) / 100, 2, '.', ' ') . ') не совпадает с ожидаемой суммой попытки оплаты (' . number_format($txAmount / 100, 2, '.', ' ') . '). Статус заказа не изменён.');
                                $upd['status']             = ($txStatus !== '' ? $txStatus : 'NEW');
                                $upd['reconcile_required'] = 1;
                                $this->model_extension_payment_tbank->addLog('WARNING', $isMissingAmt ? 'ADMIN_SYNC_AMOUNT_MISSING' : 'ADMIN_SYNC_AMOUNT_MISMATCH', [
                                    'payment_id'      => $paymentId,
                                    'order_id'        => (int)$tx['order_id'],
                                    'bank_status'     => $rawBankStatus,
                                    'expected_amount' => $txAmount,
                                    'bank_amount'     => $stateAmount,
                                    'reason'          => (string)($amtCheck['reason'] ?? 'invalid_amount'),
                                ], (int)$tx['order_id'], $paymentId);
                                $res['reconcile_required'] = true;
                                $res['conflict_warning']   = $conflictReason;
                            } elseif ($newStatus === 'CONFIRMED' && $confirmedKop <= 0) {
                                $nextConfirmed = (int)$stateAmount;
                                $upd += TbankApi::captureAccounting($tx, $nextConfirmed);
                            }
                        } elseif (TbankApi::unknownRefundBase($tx, $newStatus)) {
                            $this->model_extension_payment_tbank->updateTransaction($paymentId, ['reconcile_required' => 1]);
                            $this->sendJson(['Success' => false, 'error' => 'Неизвестна сумма фактического списания с холда. Сверьте операцию подтверждения в кабинете банка.']);
                            return;
                        } elseif (in_array($newStatus, ['REFUNDED', 'REVERSED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED'], true)) {
                            if (in_array($newStatus, ['PARTIAL_REFUNDED', 'REFUNDED'], true) && $confirmedKop <= 0 && $txAmount > 0) {
                                $nextConfirmed = $txAmount;
                                $upd['confirmed_amount'] = $nextConfirmed;
                            }
                            $recBase = in_array($newStatus, ['REVERSED', 'PARTIAL_REVERSED'], true)
                                ? $txAmount
                                : (($nextConfirmed > 0 && $nextConfirmed <= $txAmount) ? $nextConfirmed : $txAmount);
                            $rec = TbankApi::reconcileRefundState($rawBankStatus, $recBase, $nextRefunded, null, null, $res);
                            $newStatus      = (string)$rec['status'];
                            $nextRefunded   = (int)$rec['refunded_amount'];
                            $holdOrderSync  = !empty($rec['hold_order_sync']);
                            $conflictReason = (string)($rec['reason'] ?? '');
                            $upd['status']                 = $newStatus;
                            $upd[TbankApi::cancellationColumn($rawBankStatus)] = $nextRefunded;
                            $upd['admin_refunded_pending'] = 0;
                            if ($holdOrderSync) {
                                $upd['reconcile_required'] = 1;
                            }

                            if (!empty($rec['conflict'])) {
                                $this->model_extension_payment_tbank->addLog('WARNING', 'ADMIN_SYNC_REFUND_CONFLICT', [
                                    'payment_id'      => $paymentId,
                                    'order_id'        => (int)$tx['order_id'],
                                    'bank_status'     => $rawBankStatus,
                                    'bank_amount'     => $stateAmount,
                                    'reconciled_to'   => $newStatus,
                                    'refunded_amount' => $nextRefunded,
                                    'reason'          => $conflictReason,
                                ], (int)$tx['order_id'], $paymentId);
                                $res['reconciled_status']  = $newStatus;
                                $res['reconcile_required'] = $holdOrderSync;
                                $res['conflict_warning']   = $conflictReason;
                            }
                        }

                        if ($txStatus !== '' && TbankApi::isStatusRegression($txStatus, $newStatus)) {
                            $this->model_extension_payment_tbank->addLog('WARNING', 'ADMIN_SYNC_REGRESSION_IGNORED', [
                                'payment_id'      => $paymentId,
                                'current_status'  => $txStatus,
                                'incoming_status' => $newStatus,
                            ], (int)$tx['order_id'], $paymentId);
                            $this->sendJson($res);
                            return;
                        }

                        $this->model_extension_payment_tbank->updateTransaction($paymentId, $upd);

                        $hasPendingPlan = trim((string)($tx['order_sync_progress'] ?? '')) !== '';
                        $orderSyncDone = (
                            $prevReconcile === 0
                            && !$hasPendingPlan
                            && !$holdOrderSync
                            && strtoupper((string)($tx['order_sync_status'] ?? '')) === $newStatus
                            && (int)($tx['order_sync_confirmed'] ?? 0) === $nextConfirmed
                            && (int)($tx['order_sync_refunded'] ?? 0) === $nextRefunded
                        );
                        if ($holdOrderSync || $newStatus !== $txStatus || $nextRefunded !== $alreadyRefunded || $nextConfirmed !== $confirmedKop || !$orderSyncDone) {
                            if ($holdOrderSync) {
                                // Never call markOrderSyncCompleted on held conflict; deduplicate note
                                if (!$this->model_extension_payment_tbank->hasOrderHistoryWithMarker((int)$tx['order_id'], $paymentId, 'сверка GetState')) {
                                    $this->model_extension_payment_tbank->addSilentOrderHistoryNote(
                                        (int)$tx['order_id'],
                                        'Т-Банк (админка, сверка GetState · PaymentId #' . $paymentId . '): ' . $conflictReason
                                    );
                                }
                            } else {
                                $this->syncOrderStatusFromAdmin(
                                    (int)$tx['order_id'],
                                    $newStatus,
                                    $paymentId,
                                    ($stateAmount !== null && $stateAmount > 0) ? $stateAmount : $txAmount,
                                    'Сверка статуса (GetState)',
                                    $orderStoreId,
                                    $newStatus . ':' . $nextConfirmed . ':' . $nextRefunded,
                                    (string)($tx['order_sync_progress'] ?? '')
                                );
                                $this->model_extension_payment_tbank->markOrderSyncCompleted($paymentId, $newStatus, $nextConfirmed, $nextRefunded);
                            }
                        }
                    }
                    $this->sendJson($res);
                    return;

                case 'closing_receipt':
                    if (!$this->isClosingReceiptAllowed($orderStoreId)) {
                        $this->sendJson(['Success' => false, 'error' => 'Отправка закрывающего чека отключена в настройках магазина.']);
                        return;
                    }
                    if (!$orderInfoForStore || (string)($orderInfoForStore['payment_code'] ?? '') !== 'tbank') {
                        $this->sendJson(['Success' => false, 'error' => 'Для этого платежа не найден заказ, оформленный через Т-Банк.']);
                        return;
                    }
                    if (!empty($tx['closing_receipt_sent'])) {
                        $this->sendJson(['Success' => false, 'receipt_outcome' => 'stale', 'Message' => 'Закрывающий чек по платежу #' . $paymentId . ' уже был успешно отправлен ранее.']);
                        return;
                    }
                    require_once DIR_SYSTEM . 'library/tbank/TbankReceiptBuilder.php';
                    $source = TbankReceiptBuilder::closingSource($tx, (string)$tx['terminal_key']);

                    $enabled = $this->getStoreSettingValue($orderStoreId, 'payment_tbank_marking_enabled', false);
                    $strict = !empty(array_diff($source['marking_rules'] ?? [], ['plain']))
                        || ($enabled && $source['FfdVersion'] === '1.2');
                    if ($strict && ($source['FfdVersion'] !== '1.2' || $mode !== 'items')) {
                        throw new \RuntimeException('Для этого заказа включите маркировку ФФД 1.2 и оформите чек по позициям.');
                    }
                    // Parse optional Chestny Znak DataMatrix codes (FFD 1.2 MarkCode / MarkQuantity)
                    $markingMap = $this->parseMarkingJsonPost($strict);

                    // SendClosingReceipt: PaymentMethod=full_payment, direct VAT rates, Payments.AdvancePayment = net confirmed amount (Electronic = 0)
                    $closingAmountKop = $remainingKop;
                    require_once DIR_SYSTEM . 'library/tbank/TbankOperations.php';
                    $delivery = (new \TbankOperations($this->db))->closingJob((int)$tx['order_id']);
                    $deliveryDate = (int)($delivery['next_attempt'] ?? 0) >= 0 ? ($delivery['delivery_date'] ?? null) : null;
                    $receipt = null;
                    if ($mode === 'items') {
                        $markErr = $this->validateMarkingCountAgainstSelection($markingMap, $selectedQtyMap);
                        if ($markErr !== null) {
                            $this->sendJson(['Success' => false, 'error' => $markErr]);
                            return;
                        }
                        require_once DIR_SYSTEM . 'library/tbank/TbankRefundItems.php';
                        $builder = $this->createReceiptBuilder([], $orderStoreId);
                        $rate = $this->resolveOrderBankRate($orderInfoForStore, [], $orderStoreId, $tx);
                        $original = $this->transactionBreakdown($tx, $builder, $rate);
                        $captured = \TbankRefundItems::capturedBasket($tx, $original);
                        $selected = \TbankRefundItems::select($captured ?? $original, $selectedQtyMap, $includeShipping, $includeFee);
                        if ($selected === null || \TbankRefundItems::total($selected) !== $remainingKop) {
                            throw new \RuntimeException('Выберите переданные позиции на точную сумму зачёта. Позиции, исключённые при списании, недоступны.');
                        }
                        if ($strict) {
                            $profile = $this->markProfile($orderStoreId);
                            list($rules, $gtins, $requireGtin) = $this->markingContext((int)$tx['order_id'], $profile, $source);
                            $available = $captured ?? $original;
                            \TbankMarkingPolicy::assertBasket($original['items'], $available['items'], $selected['items'], $rules);
                            \TbankMarkingPolicy::assertItems($selected['items'], $rules, $markingMap);
                            foreach ($markingMap as $line => $scanned) {
                                $identity = \TbankCatalogGtins::identity($gtins, (int)$line, $requireGtin);
                                foreach ($scanned['codes'] as $code) {
                                    \TbankGtin::assertMatch($identity, $code);
                                }
                            }
                        }
                        if ($captured !== null) {
                            $receipt = $markingMap
                                ? $builder->buildCapturedReceipt($orderInfoForStore, $captured, $selected, $source, $markingMap, true, $deliveryDate)
                                : $builder->buildClosingFromSource($source, $orderInfoForStore, $closingAmountKop, $deliveryDate);
                        } else {
                            $usesOriginalBasket = $remainingKop === $txAmount && empty($source['partial_prepayment']);
                            $receipt = $builder->buildCapturedReceipt($orderInfoForStore, $original, $selected,
                                $usesOriginalBasket ? $source : null, $markingMap, true, $deliveryDate);
                        }
                    } else {
                        $receipt = $this->createReceiptBuilder([], $orderStoreId)->buildClosingFromSource($source, $orderInfoForStore, $closingAmountKop, $deliveryDate);
                    }

                    if ($receipt === null) {
                        $this->sendJson(['Success' => false, 'error' => 'Включите фискализацию 54-ФЗ в настройках для формирования закрывающего чека.']);
                        return;
                    }
                    require_once DIR_SYSTEM . 'library/tbank/TbankClosingReceipt.php';
                    $registration = [];
                    if ($strict) {
                        $connection = $this->markRegistration($orderStoreId, $tx);
                        $markMode = \TbankMarkingPolicy::mode($profile, $connection);
                        if (($this->request->post['marking_mode'] ?? 'scan') !== $markMode) {
                            throw new \RuntimeException('Способ проверки изменился. Откройте заказ снова.');
                        }
                        if ($markMode === 'registration' && $markingMap) {
                            $registration = $connection;
                        }
                        require_once DIR_SYSTEM . 'library/tbank/TbankMarkingCheck.php';
                        $checker = new \TbankMarkingCheck($profile);
                        $checker->attach($receipt, $markingMap, $this->session->data['tbank_mark_checks'] ?? [], $paymentId, $markMode);
                    }
                    // Preserve the known receipt outcome if writing the order history or audit log fails.
                    $closingResult = ['Success' => false, 'receipt_outcome' => 'review', 'Message' => \TbankClosingReceipt::REVIEW_MESSAGE];
                    $closingResult = \TbankClosingReceipt::deliver($this->db, $api, $tx, $receipt, false, $markingMap, $registration);
                    if (!empty($closingResult['Success'])) {
                        $orderCurrSym = $this->resolveStoreBankCurrencySymbol($orderStoreId, $tx);
                        $this->model_extension_payment_tbank->addSilentOrderHistoryNote(
                            (int)$tx['order_id'],
                            'Т-Банк 54-ФЗ (админка): закрывающий чек (' . number_format($closingAmountKop / 100, 2, '.', ' ') . ' ' . $orderCurrSym . ') успешно отправлен (PaymentId #' . $paymentId . ').'
                        );
                    }
                    if (empty($closingResult['Success'])) {
                        $this->model_extension_payment_tbank->addLog('WARNING', 'SendClosingReceipt:ManualFailed', [
                            'error_code' => (string)($closingResult['ErrorCode'] ?? ''),
                            'error' => (string)($closingResult['Message'] ?? ''),
                        ], (int)$tx['order_id'], $paymentId);
                    }
                    $this->sendJson($closingResult);
                    return;

                case 'reconcile_order':
                    if (!empty($tx['reconcile_required']) && trim((string)($tx['order_sync_progress'] ?? '')) === '') {
                        $this->sendJson(['Success' => false, 'error' => 'Сначала сверьте статус и суммы с банком. После этого можно завершить сверку складских движений заказа.']);
                        return;
                    }
                    $txAmountModeRec = strtolower(trim((string)($tx['amount_mode'] ?? 'full')));
                    $trackedRecStatuses = [
                        'AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'REFUNDED', 'REVERSED',
                        'PARTIAL_REVERSED', 'REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED',
                    ];
                    if ($txAmountModeRec === 'unverified_webhook' || $txAmount <= 0) {
                        $this->sendJson([
                            'Success' => false,
                            'error'   => 'Транзакция создана без локальной попытки Init (ожидаемая сумма не зафиксирована). Подтвердите оплату в ЛК Т-Бизнес и обновите заказ вручную.',
                        ]);
                        return;
                    }
                    if (!in_array($txStatus, $trackedRecStatuses, true)) {
                        $this->sendJson([
                            'Success' => false,
                            'error'   => 'Сначала выполните сверку статуса с банком (GetState) — текущий статус транзакции (' . ($txStatus ?: 'NEW') . ') не подтверждён банком.',
                        ]);
                        return;
                    }

                    $rawReconcile = (string)($this->request->post['reconcile_items'] ?? '');
                    $recDecoded   = $rawReconcile !== '' ? json_decode(html_entity_decode($rawReconcile, ENT_QUOTES, 'UTF-8'), true) : [];
                    if ($rawReconcile !== '' && !is_array($recDecoded)) {
                        $this->sendJson(['Success' => false, 'error' => 'Некорректный формат подтверждённых движений остатков (reconcile_items).']);
                        return;
                    }
                    $confirmedMoves = [
                        'applied_products' => is_array($recDecoded['applied_products'] ?? null) ? $recDecoded['applied_products'] : [],
                        'pending_products' => is_array($recDecoded['pending_products'] ?? null) ? $recDecoded['pending_products'] : [],
                        'applied_options'  => is_array($recDecoded['applied_options'] ?? null) ? $recDecoded['applied_options'] : [],
                        'pending_options'  => is_array($recDecoded['pending_options'] ?? null) ? $recDecoded['pending_options'] : [],
                    ];

                    require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
                    $recStatusKey    = TbankApi::getOrderStatusSettingKey($txStatus);
                    $recTargetOcId   = $recStatusKey !== '' ? (int)$this->getStoreSettingValue($orderStoreId, $recStatusKey, 0) : 0;
                    $recProcRaw      = $this->getStoreConfigValue($orderStoreId, 'config_processing_status', []);
                    $recCompRaw      = $this->getStoreConfigValue($orderStoreId, 'config_complete_status', []);
                    $recStockIds     = array_values(array_unique(array_filter(array_merge(
                        is_array($recProcRaw) ? array_map('intval', $recProcRaw) : [],
                        is_array($recCompRaw) ? array_map('intval', $recCompRaw) : []
                    ))));
                    if (empty($recStockIds)) {
                        $recStockIds = [2, 5];
                    }
                    $recCompleteIds  = is_array($recCompRaw) ? array_values(array_unique(array_filter(array_map('intval', $recCompRaw)))) : [];
                    if (empty($recCompleteIds)) {
                        $recCompleteIds = [5];
                    }
                    $recAffiliateAuto = (bool)$this->getStoreConfigValue($orderStoreId, 'config_affiliate_auto', false);
                    $recCurrSym = $this->resolveStoreBankCurrencySymbol($orderStoreId, $tx);
                    $recAmtDisp = ($txStatus === 'CONFIRMED' && $confirmedKop > 0) ? $confirmedKop : $txAmount;
                    $recComment = sprintf(
                        'Т-Банк (админка): Завершение сверки заказа · статус %s · %.2f %s (PaymentId #%s)',
                        $txStatus,
                        $recAmtDisp / 100,
                        $recCurrSym,
                        $paymentId
                    );
                    $recPlanKey = $txStatus . ':' . $recTargetOcId . ':' . $confirmedKop . ':' . $alreadyRefunded;

                    $recRes = $this->model_extension_payment_tbank->confirmReconciledOrderSync(
                        $paymentId,
                        (int)$tx['order_id'],
                        $recTargetOcId,
                        $recTargetOcId <= 0 ? ($recComment . ' (статус заказа не изменялся по настройке модуля)') : $recComment,
                        $recStockIds,
                        $recCompleteIds,
                        $recPlanKey,
                        (string)($tx['order_sync_progress'] ?? ''),
                        $confirmedMoves,
                        $recAffiliateAuto,
                        $txStatus
                    );

                    if (empty($recRes['ok'])) {
                        $this->model_extension_payment_tbank->addLog('WARNING', 'ADMIN_STOCK_RECONCILE_FAILED', [
                            'payment_id' => $paymentId,
                            'order_id'   => (int)$tx['order_id'],
                            'stage'      => (string)($recRes['stage'] ?? 'unknown'),
                            'error'      => (string)($recRes['error'] ?? ''),
                        ], (int)$tx['order_id'], $paymentId);
                        $this->sendJson([
                            'Success' => false,
                            'stage'   => (string)($recRes['stage'] ?? 'unknown'),
                            'error'   => (string)($recRes['error'] ?? ('Не удалось завершить сверку (этап: ' . (string)($recRes['stage'] ?? 'unknown') . ').')),
                        ]);
                        return;
                    }

                    $this->model_extension_payment_tbank->markOrderSyncCompleted($paymentId, $txStatus, $confirmedKop, $alreadyRefunded);
                    $appliedExtras = is_array($recRes['extras']['applied'] ?? null)
                        ? $recRes['extras']['applied']
                        : (is_array($recRes['extras'] ?? null) ? $recRes['extras'] : []);
                    $this->model_extension_payment_tbank->addLog('INFO', 'ADMIN_STOCK_RECONCILE_COMPLETED', [
                        'payment_id'      => $paymentId,
                        'order_id'        => (int)$tx['order_id'],
                        'status'          => $txStatus,
                        'order_status_id' => $recTargetOcId,
                        'was_superseded'  => !empty($recRes['was_superseded']),
                        'applied_prods'   => count($confirmedMoves['applied_products']),
                        'pending_prods'   => count($confirmedMoves['pending_products']),
                        'applied_opts'    => count($confirmedMoves['applied_options']),
                        'pending_opts'    => count($confirmedMoves['pending_options']),
                        'extras'          => $appliedExtras,
                    ], (int)$tx['order_id'], $paymentId);

                    $this->sendJson([
                        'Success'         => true,
                        'stage'           => 'completed',
                        'order_status_id' => $recTargetOcId,
                        'was_superseded'  => !empty($recRes['was_superseded']),
                        'extras'          => $appliedExtras,
                    ]);
                    return;
            }
        } catch (\Throwable $actionErr) {
            $this->model_extension_payment_tbank->addLog('ERROR', 'ADMIN_TX_ACTION_ERROR', [
                'action'     => $action,
                'payment_id' => $paymentId,
                'error'      => $actionErr->getMessage(),
            ], isset($tx['order_id']) ? (int)$tx['order_id'] : null, $paymentId);
            $this->sendJson($closingResult ?? [
                'Success' => false,
                'error'   => $actionErr->getMessage(),
            ]);
            return;
        } finally {
            $this->model_extension_payment_tbank->releaseAdvisoryLock($lockName);
        }
    }

    /**
     * AJAX POST: Clear DB logs and file logs (including rotated .log.1 backup).
     */
    public function clearLogs(): void
    {
        if (!$this->requirePostAndPermission()) {
            return;
        }

        $this->load->model('extension/payment/tbank');
        $this->model_extension_payment_tbank->clearLogs();

        $logFile = DIR_LOGS . 'tbank_acquiring.log';
        $clearedFile = !is_file($logFile) || @file_put_contents($logFile, '', LOCK_EX) !== false;
        $clearedRotation = !is_file($logFile . '.1') || @unlink($logFile . '.1');
        $success = $clearedFile && $clearedRotation;
        $this->sendJson([
            'success' => $success,
            'error' => $success ? '' : 'Записи в базе очищены. Не удалось очистить один из файлов журнала.',
            'logs' => array_map(static function (array $row): array {
                return array_intersect_key($row, array_flip(['date_added', 'level', 'method', 'payload']));
            }, $this->model_extension_payment_tbank->getLogs(60)),
        ]);
    }

    public function install(): void
    {
        $this->load->model('extension/payment/tbank');
        $this->model_extension_payment_tbank->install();
        $this->load->model('setting/setting');
        $saved = $this->model_setting_setting->getSetting('payment_tbank', 0);
        // Mark a fresh install before OpenCart can enable the method from its extension list.
        if (empty($saved['payment_tbank_terminal_key']) && !array_key_exists('payment_tbank_activation_receipt', $saved)) {
            $saved['payment_tbank_activation_receipt'] = '';
            $this->model_setting_setting->editSetting('payment_tbank', $saved, 0);
        }
        if ('O' === 'T') {
            $this->model_extension_payment_tbank->ensureAuthorizedHoldStatus();
        }
    }

    public function uninstall(): void
    {
        $this->load->model('extension/payment/tbank');
        $this->model_extension_payment_tbank->uninstall();
    }

    /**
     * Updates OpenCart order status + history directly after manual Admin Confirm / Cancel / GetState
     * so orders never stay stuck on AUTHORIZED when the subsequent T-Bank webhook sees an already-updated tx status.
     * Also passes store-specific paid status IDs and restoreStock flag for full refunds/reversals.
     */
    private function syncOrderStatusFromAdmin(
        int $orderId,
        string $tbankStatus,
        string $paymentId,
        int $amountKop,
        string $actionLabel,
        int $storeId = 0,
        string $planKey = '',
        string $existingProgress = ''
    ): void {
        $tbankStatus = strtoupper($tbankStatus);
        if ($orderId <= 0) {
            return;
        }
        $failStatuses = ['REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED'];
        if (in_array($tbankStatus, $failStatuses, true) && $this->model_extension_payment_tbank->hasPaidTransaction($orderId, $paymentId)) {
            $this->model_extension_payment_tbank->addSilentOrderHistoryNote(
                $orderId,
                'Т-Банк (админка): статус просроченной/отклонённой попытки #' . $paymentId . ' (' . $tbankStatus . ') пропущен, т.к. заказ уже оплачен.'
            );
            return;
        }
        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        $statusKey  = ($tbankStatus === 'NEW') ? 'payment_tbank_order_status_new' : TbankApi::getOrderStatusSettingKey($tbankStatus);
        $ocStatusId = $statusKey !== '' ? (int)$this->getStoreSettingValue($storeId, $statusKey, 0) : 0;
        $currSym    = $this->resolveStoreBankCurrencySymbol($storeId);
        $comment    = sprintf(
            'Т-Банк (админка): %s · статус %s · %.2f %s (PaymentId #%s)',
            $actionLabel,
            $tbankStatus,
            $amountKop / 100,
            $currSym,
            $paymentId
        );
        $trimmedProgress = trim($existingProgress);
        if ($ocStatusId <= 0 && $trimmedProgress === '') {
            $this->model_extension_payment_tbank->addSilentOrderHistoryNote(
                $orderId,
                $comment . ' (статус заказа не изменялся по настройке модуля)'
            );
            return;
        }
        $procStatuses = $this->getStoreConfigValue($storeId, 'config_processing_status', []);
        $compStatuses = $this->getStoreConfigValue($storeId, 'config_complete_status', []);
        $stockDeductStatusIds = array_values(array_unique(array_filter(array_merge(
            is_array($procStatuses) ? array_map('intval', $procStatuses) : [],
            is_array($compStatuses) ? array_map('intval', $compStatuses) : []
        ))));
        if (empty($stockDeductStatusIds)) {
            $stockDeductStatusIds = [2, 5];
        }

        $compStatusIds = is_array($compStatuses) ? array_values(array_unique(array_filter(array_map('intval', $compStatuses)))) : [];
        if (empty($compStatusIds)) {
            $compStatusIds = [5];
        }
        $affiliateAuto = (bool)$this->getStoreConfigValue($storeId, 'config_affiliate_auto', false);

        if ($paymentId !== '') {
            $this->model_extension_payment_tbank->executeOrderSyncWithPlan(
                $paymentId,
                $orderId,
                $ocStatusId,
                $ocStatusId <= 0 ? ($comment . ' (статус заказа не изменялся по настройке модуля)') : $comment,
                $stockDeductStatusIds,
                $planKey !== '' ? $planKey : ($tbankStatus . ':' . $ocStatusId . ':' . $amountKop),
                $trimmedProgress,
                $compStatusIds,
                $affiliateAuto
            );
            return;
        }
        $this->model_extension_payment_tbank->updateOrderStatusSilently($orderId, $ocStatusId, $comment, $stockDeductStatusIds, true);
    }

    private function gatewayErrors(int $storeId, array $post): array
    {
        $saved = (string)$this->getStoreSettingValue($storeId, 'payment_tbank_environment', '');
        $env = (string)($post['payment_tbank_environment'] ?? $saved);
        if ($env !== $saved && $env !== 'production_tinkoff') {
            return ['environment' => 'Выберите стандартное подключение Т-Банка (securepay.tinkoff.ru).'];
        }
        $customUrl = (string)$this->getStoreSettingValue($storeId, 'payment_tbank_custom_api_url', '');
        if (isset($post['payment_tbank_custom_api_url']) && $post['payment_tbank_custom_api_url'] !== $customUrl) {
            return ['environment' => 'Для новых подключений используется securepay.tinkoff.ru.'];
        }
        $testGateway = $env === 'test';
        if ($env === 'custom') {
            if (TbankApi::validateHttpsEndpoint($customUrl) === null) {
                return ['environment' => 'Сохранённый адрес недоступен. Выберите стандартное подключение Т-Банка (securepay.tinkoff.ru).'];
            }
            $host = rtrim((string)parse_url(trim($customUrl), PHP_URL_HOST), '.');
            $testGateway = strcasecmp($host, (string)parse_url(TbankApi::ENDPOINT_TEST, PHP_URL_HOST)) === 0;
        }
        if ($testGateway) {
            $terminal = trim((string)($post['payment_tbank_terminal_key'] ?? $this->getStoreSettingValue($storeId, 'payment_tbank_terminal_key', '')));
            if (strcasecmp(substr($terminal, -4), 'DEMO') === 0) {
                return ['environment' => 'Для терминала с суффиксом DEMO выберите стандартный шлюз Т-Банка (securepay.tinkoff.ru).'];
            }
        }
        return [];
    }

    protected function validate(int $storeId = 0): bool
    {
        if (!$this->user->hasPermission('modify', 'extension/payment/tbank')) {
            $this->error['warning'] = $this->lang('error_permission', 'У вас недостаточно прав для изменения настроек модуля Т-Банк!');
        }

        if (!empty($this->request->post['payment_tbank_status'])) {
            $terminal = trim((string)($this->request->post['payment_tbank_terminal_key'] ?? ''));
            if ($terminal === '') {
                $this->error['terminal_key'] = $this->lang('error_terminal_key', 'Укажите TerminalKey из личного кабинета Т-Банк Бизнес!');
            }
            if ($this->storeSettings()->secretForTerminal($storeId, $terminal, $this->submittedTerminalSecret($this->request->post)) === '') {
                $this->error['secret_key'] = $this->lang('error_secret_key', 'Укажите секретный пароль терминала!');
            }
        }

        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';

        $post = $this->request->post;
        $gatewayErrors = $this->gatewayErrors($storeId, $post);
        // An existing DEMO/stand mismatch must not prevent switching checkout off.
        if (isset($gatewayErrors['environment']) && (string)($post['payment_tbank_status'] ?? '') === '0'
            && !isset($post['payment_tbank_custom_api_url'])
            && (!isset($post['payment_tbank_environment']) || $post['payment_tbank_environment'] === $this->getStoreSettingValue($storeId, 'payment_tbank_environment', ''))
            && isset($this->gatewayErrors($storeId, [])['environment'])) {
            unset($gatewayErrors['environment']);
        }
        $this->error += $gatewayErrors;
        if (!empty($post['payment_tbank_status'])) {
            $source = strtoupper(trim((string)($this->getStoreConfigValue($storeId, 'config_currency', 'RUB') ?: 'RUB')));
            require_once DIR_SYSTEM . 'library/tbank/TbankStoreSettings.php';
            if (\TbankStoreSettings::bankRate($this->currency ?? null, $source) <= 0) {
                $this->error['warning'] = 'Для платежей в рублях включите RUB в валютах магазина и проверьте курс.';
            }
        }


        $sslMode = (string)($this->request->post['payment_tbank_ssl_mode'] ?? '');
        if ($sslMode === 'custom_pem') {
            $pemPath = (string)($this->request->post['payment_tbank_custom_pem_path'] ?? '');
            if (TbankApi::validateCustomPemPath($pemPath) === null) {
                $this->error['custom_pem_path'] = 'Укажите существующий читаемый .pem/.crt/.cer файл в каталоге сертификатов или storage.';
            }
        }

        $autoStatuses = [];
        if (($post['payment_tbank_pay_type'] ?? '') === 'T' && ($post['payment_tbank_auto_confirm_mode'] ?? '') === 'auto_on_status') {
            $autoStatuses['payment_tbank_auto_confirm_status_id'] = 'Во вкладке «Детали и способы оплаты» выберите статус заказа для автоматического списания холда.';
        }
        if (!empty($post['payment_tbank_fiscal_enabled']) && ($post['payment_tbank_closing_receipt_mode'] ?? '') === 'auto_on_status') {
            $autoStatuses['payment_tbank_closing_receipt_status_id'] = 'Во вкладке «54-ФЗ и Чеки» выберите статус передачи товара для автоматической отправки второго чека.';
        }
        if ($autoStatuses) {
            $knownStatuses = array_column($this->model_localisation_order_status->getOrderStatuses(), null, 'order_status_id');
            foreach ($autoStatuses as $key => $message) {
                $id = $post[$key] ?? $this->getStoreSettingValue($storeId, $key, 0);
                if (!is_scalar($id) || !ctype_digit((string)$id) || (int)$id <= 0 || !isset($knownStatuses[(int)$id])) {
                    $this->error['auto_status'] = $message;
                    break;
                }
            }
        }

        if (!empty($post['payment_tbank_fiscal_enabled'])) {
            $emailCompany = trim((string)($this->request->post['payment_tbank_email_company'] ?? ''));
            if ($emailCompany !== '' && filter_var($emailCompany, FILTER_VALIDATE_EMAIL) === false) {
                $this->error['email_company'] = 'Укажите корректный Email компании для поля EmailCompany в чеке 54-ФЗ (или оставьте поле пустым — подставится e-mail магазина).';
            }
        }

        return !$this->error;
    }

    private function requirePostAndPermission(): bool
    {
        if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->response->addHeader($this->request->server['SERVER_PROTOCOL'] . ' 405 Method Not Allowed');
            $this->sendJson(['success' => false, 'ok' => false, 'error' => 'Требуется HTTP POST запрос.']);
            return false;
        }

        if (!$this->user->hasPermission('modify', 'extension/payment/tbank')) {
            $this->response->addHeader($this->request->server['SERVER_PROTOCOL'] . ' 403 Forbidden');
            $this->sendJson(['success' => false, 'ok' => false, 'error' => 'Недостаточно прав для управления модулем Т-Банк.']);
            return false;
        }

        return true;
    }

    private function lang(string $key, string $fallback): string
    {
        $val = (string)$this->language->get($key);
        if ($val === '' || $val === $key) {
            return $fallback;
        }
        return $val;
    }

    private function resolveDefaultOrderStatuses(array $orderStatuses, array $preferredIds): array
    {
        $byId = [];
        foreach ($orderStatuses as $row) {
            $id = (int)($row['order_status_id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $byId[$id] = trim((string)($row['name'] ?? ''));
        }

        reset($byId);
        $firstId = !empty($byId) ? (int)key($byId) : 1;
        $storeDefault = (int)$this->config->get('config_order_status_id');
        if (!isset($byId[$storeDefault])) {
            $storeDefault = $firstId;
        }

        $pick = static function (array $patterns, array $fallbackIds, int $finalFallback) use ($byId): int {
            foreach ($patterns as $pattern) {
                foreach ($byId as $id => $name) {
                    if (preg_match('~' . $pattern . '~iu', $name)) {
                        return (int)$id;
                    }
                }
            }
            foreach ($fallbackIds as $candId) {
                $candId = (int)$candId;
                if ($candId > 0 && isset($byId[$candId])) {
                    return $candId;
                }
            }
            return $finalFallback;
        };

        $statusNew = $pick(
            ['ожидает оплат', 'ожидание', 'pending', 'awaiting', 'новый'],
            [$storeDefault, (int)($preferredIds['new'] ?? 1), 1],
            $storeDefault
        );

        $statusAuthorized = $pick(
            ['оплата заморожена на карте', 'оплата заморожена', 'холд', 'заморож', 'authorized', 'в обработке', 'обработка', 'processing'],
            [(int)($preferredIds['authorized'] ?? 2), 2, $statusNew],
            $statusNew
        );

        $statusConfirmed = $pick(
            ['оплачен', 'оплата получена', 'подтвержд', 'сделка завершена', 'выполнен', 'доставлен', 'завершен', 'завершён', 'обработан', 'paid', 'complete', 'processed'],
            [(int)($preferredIds['confirmed'] ?? 5), 5, 15, 2],
            $statusAuthorized
        );

        $statusRefunded = $pick(
            ['полный возврат', 'возврат', 'возвращ', 'возмещ', 'refund', 'reversed', 'отмена и аннул', 'отменен', 'отменён', 'canceled', 'cancelled'],
            [(int)($preferredIds['refunded'] ?? 11), 11, 12, 7],
            $firstId
        );

        $statusPartialRefund = $pick(
            ['частичн', 'возврат', 'возвращ', 'возмещ', 'refund', 'reversed'],
            [(int)($preferredIds['partial_refund'] ?? 11), $statusRefunded, 11, 12],
            $statusRefunded
        );

        $statusRejected = $pick(
            ['отклонен', 'отклонён', 'отказ', 'неудал', 'не удал', 'ошибка', 'истек', 'истёк', 'отменен', 'отменён', 'аннулир', 'анулир', 'failed', 'denied', 'rejected', 'expired', 'canceled', 'voided'],
            [(int)($preferredIds['rejected'] ?? 10), 10, 8, 7, 14, 16],
            $firstId
        );

        $statusClosing = $pick(
            ['^(?:заказ\s+)?вруч[её]н(?:\s+(?:покупателю|получателю|клиенту))?$',
                '^(?:заказ\s+)?(?:выдан|доставлен)\s+(?:покупателю|получателю|клиенту)$',
                '^(?:заказ\s+)?получен\s+(?:покупателем|получателем|клиентом)$',
                '^(?:заказ\s+)?(?:доставлен|выдан)$', '^delivered(?: to (?:the )?(?:customer|recipient))?$',
                '^picked up by (?:the )?customer$'],
            [],
            0
        );

        $statusConfirmTrigger = $pick(
            ['^(?:заказ\s+)?собран(?: и готов к отправке)?$', '^(?:заказ\s+)?передан в доставку$', '^в доставке$', '^(?:заказ\s+)?отгружен$',
                '^(?:заказ\s+)?отправлен(?:\s+(?:покупателю|клиенту|почтой(?:\s+россии)?))?$',
                '^в обработке$', '^обработка$', '^shipped$', '^processing$'],
            [],
            0
        );

        return [
            'new'             => $statusNew,
            'authorized'      => $statusAuthorized,
            'confirmed'       => $statusConfirmed,
            'partial_refund'  => $statusPartialRefund,
            'refunded'        => $statusRefunded,
            'rejected'        => $statusRejected,
            'closing'         => $statusClosing,
            'confirm_trigger' => $statusConfirmTrigger,
        ];
    }

    private function generateSecureToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * AJAX POST: Preview 54-FZ Receipt JSON & tabular lines for a real OpenCart order ID or sample cart.
     */
    public function previewReceipt(): void
    {
        if (!$this->requirePostAndPermission()) {
            return;
        }

        try {
            $post       = $this->request->post;
            $storeId    = max(0, (int)($this->request->get['store_id'] ?? $post['store_id'] ?? 0));
            $orderId    = (int)($post['preview_order_id'] ?? 0);
            $builder    = $this->createReceiptBuilder($post, $storeId);
            $amountMode = trim((string)($post['payment_tbank_amount_mode'] ?? ($this->getStoreSettingValue($storeId, 'payment_tbank_amount_mode', 'full') ?: 'full')));
            if (!in_array($amountMode, ['full', 'without_shipping', 'percent', 'fixed'], true)) {
                $amountMode = 'full';
            }
            $exclShip = ($amountMode === 'without_shipping');

            $prepayPct = max(1.0, min(100.0, (float)($post['payment_tbank_prepayment_percent'] ?? ($this->hasStoreSetting($storeId, 'payment_tbank_prepayment_percent') ? $this->getStoreSettingValue($storeId, 'payment_tbank_prepayment_percent', 30) : 30))));
            $prepayFix = max(1.0, (float)($post['payment_tbank_prepayment_fixed'] ?? ($this->hasStoreSetting($storeId, 'payment_tbank_prepayment_fixed') ? $this->getStoreSettingValue($storeId, 'payment_tbank_prepayment_fixed', 1000) : 1000)));
            $cfgPm     = trim((string)($post['payment_tbank_payment_method'] ?? ($this->getStoreSettingValue($storeId, 'payment_tbank_payment_method', 'full_prepayment') ?: 'full_prepayment')));

            $computePreviewAmounts = static function (int $fullKop, array $orderTotals, float $rate) use ($amountMode, $exclShip, $prepayPct, $prepayFix, $cfgPm): array {
                $baseKop = $fullKop;
                if ($exclShip) {
                    $shipKop = 0;
                    foreach ($orderTotals as $tot) {
                        if (($tot['code'] ?? '') === 'shipping' && (float)($tot['value'] ?? 0) > 0) {
                            $shipKop += (int)round((float)$tot['value'] * $rate * 100);
                        }
                    }
                    if ($shipKop > 0 && $fullKop > $shipKop) {
                        $baseKop = max(100, $fullKop - $shipKop);
                    }
                } elseif ($amountMode === 'percent') {
                    $baseKop = max(100, (int)round($fullKop * ($prepayPct / 100.0)));
                } elseif ($amountMode === 'fixed') {
                    $baseKop = min($fullKop, max(100, (int)round($prepayFix * 100)));
                }

                $overridePm = (
                    in_array($amountMode, ['percent', 'fixed'], true)
                    && $baseKop < $fullKop
                    && $cfgPm === 'full_prepayment'
                ) ? 'prepayment' : null;

                return [$baseKop, 0, $overridePm];
            };

            if ($orderId > 0) {
                $this->load->model('sale/order');
                $this->load->model('extension/payment/tbank');
                $orderInfo = $this->model_sale_order->getOrder($orderId);
                if (!$orderInfo) {
                    $this->sendJson(['success' => false, 'error' => 'Заказ #' . $orderId . ' не найден в OpenCart.']);
                    return;
                }
                $products = $this->model_extension_payment_tbank->getOrderProductsWithTaxClass($orderId);
                if (empty($products)) {
                    $products = $this->model_sale_order->getOrderProducts($orderId);
                }
                $totals   = $this->model_sale_order->getOrderTotals($orderId);
                $vouchers = $this->model_extension_payment_tbank->getOrderVouchers($orderId);
                $rubRate  = $this->resolveOrderBankRate($orderInfo, $post, (int)($orderInfo['store_id'] ?? $storeId));
                $fullKop  = max(100, (int)round((float)$orderInfo['total'] * $rubRate * 100));
                [$amountKop, $feeKop, $overridePm] = $computePreviewAmounts($fullKop, $totals, $rubRate);
                $receipt = $builder->build($orderInfo, $products, $totals, $amountKop, $rubRate, $overridePm, false, $feeKop, $exclShip, [], $vouchers);
                $source  = 'order';
            } else {
                $orderInfo = [
                    'order_id'  => 1042,
                    'email'     => 'customer@example.ru',
                    'telephone' => '8 (999) 123-45-67',
                    'total'     => 5100.00,
                ];
                $products = [
                    [
                        'order_product_id' => 1,
                        'name'             => 'Кроссовки беговые',
                        'model'            => 'RUN-42',
                        'quantity'         => 1,
                        'price'            => 4500.00,
                        'total'            => 4500.00,
                        'tax_class_id'     => 0,
                        'options'          => [['name' => 'Размер', 'value' => '42', 'type' => 'select']],
                    ],
                    [
                        'order_product_id' => 2,
                        'name'             => 'Носки спортивные',
                        'model'            => 'SCK-01',
                        'quantity'         => 2,
                        'price'            => 150.00,
                        'total'            => 300.00,
                        'tax_class_id'     => 0,
                        'options'          => [],
                    ],
                ];
                $totals = [
                    ['code' => 'sub_total', 'title' => 'Сумма', 'value' => 4800.00],
                    ['code' => 'shipping', 'title' => 'СДЭК: Доставка курьером до двери (с примеркой)', 'value' => 500.00],
                    ['code' => 'coupon', 'title' => 'Промокод SALE200', 'value' => -200.00],
                    ['code' => 'total', 'title' => 'Итого', 'value' => 5100.00],
                ];
                [$amountKop, $feeKop, $overridePm] = $computePreviewAmounts(510000, $totals, 1.0);
                $receipt = $builder->build($orderInfo, $products, $totals, $amountKop, 1.0, $overridePm, false, $feeKop, $exclShip);
                $source  = 'sample';
            }

            $itemsSumKop = 0;
            foreach ($receipt['Items'] ?? [] as $it) {
                $itemsSumKop += (int)($it['Amount'] ?? 0);
            }

            $this->sendJson([
                'success'       => true,
                'source'        => $source,
                'order_id'      => (int)$orderInfo['order_id'],
                'total_kop'     => $amountKop,
                'items_sum_kop' => $itemsSumKop,
                'is_balanced'   => ($itemsSumKop === $amountKop),
                'receipt'       => $receipt,
            ]);
        } catch (\Throwable $e) {
            $this->sendJson(['success' => false, 'error' => 'Ошибка предпросмотра чека: ' . $e->getMessage()]);
        }
    }

    /** Reverse OpenCart Request::clean once, only for a newly submitted password. */
    private function submittedTerminalSecret(array $post): string
    {
        $value = $post['payment_tbank_secret_key'] ?? '';
        return is_string($value) ? trim(htmlspecialchars_decode($value, ENT_QUOTES)) : '';
    }

    private function createApiClient(array $overrides = [], int $storeId = 0, ?string $paymentTerminal = null): TbankApi
    {
        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        $this->load->model('extension/payment/tbank');

        if ($paymentTerminal !== null) {
            $options = $this->storeSettings()->gatewayOptions($storeId, $paymentTerminal);
        } else {
            $terminal = trim((string)($overrides['payment_tbank_terminal_key'] ?? $this->getStoreSettingValue($storeId, 'payment_tbank_terminal_key', '')));
            $secret = $this->storeSettings()->secretForTerminal($storeId, $terminal, $this->submittedTerminalSecret($overrides));
            $options = $terminal !== '' && $secret !== '' ? ['terminal_key' => $terminal, 'secret_key' => $secret] : [];
            foreach (['environment', 'custom_api_url', 'ssl_mode', 'custom_pem_path'] as $name) {
                $key = 'payment_tbank_' . $name;
                $options[$name] = $overrides[$key] ?? $this->getStoreSettingValue($storeId, $key, '');
            }
        }
        if (empty($options['secret_key'])) {
            throw new \RuntimeException('Нет реквизитов терминала исходного платежа. Проверьте подключения выбранной витрины.');
        }
        $options['logging_enabled'] = (bool)$this->getStoreSettingValue($storeId, 'payment_tbank_logging_enabled', false);
        $options['mask_sensitive'] = (bool)$this->getStoreSettingValue($storeId, 'payment_tbank_mask_sensitive', true);

        return new TbankApi($options, function (string $level, string $method, array $context) {
            $this->model_extension_payment_tbank->addLog($level, $method, $context);
        });
    }

    private function resolveClosingReceiptMode(int $storeId = 0): string
    {
        if ($this->hasStoreSetting($storeId, 'payment_tbank_closing_receipt_mode')) {
            $mode = (string)$this->getStoreSettingValue($storeId, 'payment_tbank_closing_receipt_mode', 'disabled');
            if (in_array($mode, ['disabled', 'manual', 'auto_on_status'], true)) {
                return $mode;
            }
        }
        return $this->getStoreSettingValue($storeId, 'payment_tbank_auto_closing_receipt', false) ? 'manual' : 'disabled';
    }

    private function isClosingReceiptAllowed(int $storeId = 0): bool
    {
        if (!$this->getStoreSettingValue($storeId, 'payment_tbank_fiscal_enabled', false)) {
            return false;
        }
        return $this->resolveClosingReceiptMode($storeId) !== 'disabled';
    }

    private function createReceiptBuilder(array $overrides = [], int $storeId = 0): TbankReceiptBuilder
    {
        require_once DIR_SYSTEM . 'library/tbank/TbankReceiptBuilder.php';
        $taxClassMap  = $overrides['payment_tbank_tax_class_map'] ?? $this->getStoreSettingValue($storeId, 'payment_tbank_tax_class_map', []);
        $hasOverrides = !empty($overrides);

        $sendBasket = $hasOverrides
            ? !empty($overrides['payment_tbank_send_basket_items'])
            : ($this->hasStoreSetting($storeId, 'payment_tbank_send_basket_items') ? (bool)$this->getStoreSettingValue($storeId, 'payment_tbank_send_basket_items', false) : true);
        $normPhone = $hasOverrides
            ? !empty($overrides['payment_tbank_normalize_phone_e164'])
            : ($this->hasStoreSetting($storeId, 'payment_tbank_normalize_phone_e164') ? (bool)$this->getStoreSettingValue($storeId, 'payment_tbank_normalize_phone_e164', false) : true);

        return new TbankReceiptBuilder([
            'ffd_version'           => $overrides['payment_tbank_ffd_version'] ?? ($this->getStoreSettingValue($storeId, 'payment_tbank_ffd_version', '1.2') ?: '1.2'),
            'taxation'              => $overrides['payment_tbank_taxation'] ?? ($this->getStoreSettingValue($storeId, 'payment_tbank_taxation', 'usn_income') ?: 'usn_income'),
            'vat_mode'              => $overrides['payment_tbank_vat_mode'] ?? ($this->getStoreSettingValue($storeId, 'payment_tbank_vat_mode', 'single') ?: 'single'),
            'default_vat'           => $overrides['payment_tbank_default_vat'] ?? ($this->getStoreSettingValue($storeId, 'payment_tbank_default_vat', 'vat105') ?: 'vat105'),
            'shipping_vat'          => $overrides['payment_tbank_shipping_vat'] ?? ($this->getStoreSettingValue($storeId, 'payment_tbank_shipping_vat', 'vat105') ?: 'vat105'),
            'tax_class_map'         => is_array($taxClassMap) ? $taxClassMap : [],
            'payment_method'        => $overrides['payment_tbank_payment_method'] ?? ($this->getStoreSettingValue($storeId, 'payment_tbank_payment_method', 'full_prepayment') ?: 'full_prepayment'),
            'payment_object'        => $overrides['payment_tbank_payment_object'] ?? ($this->getStoreSettingValue($storeId, 'payment_tbank_payment_object', 'commodity') ?: 'commodity'),
            'measurement_unit'      => $overrides['payment_tbank_measurement_unit'] ?? ($this->getStoreSettingValue($storeId, 'payment_tbank_measurement_unit', 'шт') ?: 'шт'),
            'item_name_mode'        => $overrides['payment_tbank_receipt_item_name_mode'] ?? ($this->getStoreSettingValue($storeId, 'payment_tbank_receipt_item_name_mode', 'name_options') ?: 'name_options'),
            'email_company'         => trim((string)($overrides['payment_tbank_email_company'] ?? ($this->getStoreSettingValue($storeId, 'payment_tbank_email_company', '') ?: $this->getStoreConfigValue($storeId, 'config_email', '')))),
            'fallback_email'        => $overrides['payment_tbank_fallback_email'] ?? ($this->getStoreSettingValue($storeId, 'payment_tbank_fallback_email', '') ?: $this->getStoreConfigValue($storeId, 'config_email', '')),
            'send_basket_items'     => $sendBasket,
            'order_summary_name'    => (string)($overrides['payment_tbank_order_summary_name'] ?? ($this->getStoreSettingValue($storeId, 'payment_tbank_order_summary_name', 'Оплата заказа №{order_id}') ?: 'Оплата заказа №{order_id}')),
            'shipping_receipt_name' => (string)($overrides['payment_tbank_shipping_receipt_name'] ?? ($this->getStoreSettingValue($storeId, 'payment_tbank_shipping_receipt_name', '') ?: '')),
            'normalize_phone_e164'  => $normPhone,
        ]);
    }

    private function resolveOrderBankRate(array $orderInfo, array $overrides = [], int $storeId = 0, array $tx = []): float
    {
        $pricing = json_decode((string)($tx['pricing_json'] ?? ''), true);
        $savedRate = (float)($pricing['rate'] ?? 0);
        if ($savedRate > 0 && is_finite($savedRate)) {
            return $savedRate;
        }
        $source = strtoupper(trim((string)($this->getStoreConfigValue($storeId, 'config_currency', 'RUB') ?: 'RUB')));
        require_once DIR_SYSTEM . 'library/tbank/TbankStoreSettings.php';
        if ($tx && $this->getStoreSettingValue($storeId, 'payment_tbank_bank_currency', 'RUB') === 'store') {
            return 1.0;
        }
        $rate = \TbankStoreSettings::bankRate($this->currency ?? null, $source);
        if ($rate <= 0) {
            throw new \RuntimeException('Для пересчёта чека включите RUB в валютах магазина и проверьте курс.');
        }
        return $rate;
    }

    private function markReadiness(array $profile, array $registration, array $settings, int $storeId): array
    {
        require_once DIR_SYSTEM . 'library/tbank/TbankReceiptBuilder.php';
        $issues = \TbankMarkingPolicy::readiness($profile, $registration, $settings['payment_tbank_ffd_version'] ?? '1.2',
            !empty($settings['payment_tbank_send_basket_items']), $settings['payment_tbank_payment_method'] ?? 'full_prepayment',
            $settings['payment_tbank_closing_receipt_mode'] ?? 'manual');
        if (isset($settings['payment_tbank_fiscal_enabled']) && !$settings['payment_tbank_fiscal_enabled']) {
            $issues[] = 'Включите фискализацию, чтобы выпустить чек с DataMatrix.';
        }
        try {
            \TbankMarkingPolicy::validateCatalog($this->db, $storeId, $profile);
        } catch (\RuntimeException $error) {
            $issues[] = $error->getMessage();
        }
        if (empty($profile['column']) && empty($profile['attribute']) && empty($profile['categories'])
            && empty($profile['marked']) && empty($profile['default_plain'])) {
            $issues[] = 'Выберите источник признака маркировки или задайте правила для товаров.';
        }
        return $issues;
    }

    private function adminHelp()
    {
        $base = DIR_SYSTEM . 'library/tbank/';
        return [
            'admin_help_css' => file_get_contents($base . 'admin-help.css'),
            'admin_help_js' => file_get_contents($base . 'admin-help.js'),
            'marking_help_json' => file_get_contents($base . 'marking-help.json'),
        ];
    }

    private function markRegistration($storeId, array $tx)
    {
        $gateway = $this->storeSettings()->gatewayOptions((int)$storeId, (string)($tx['terminal_key'] ?? ''));
        return \TbankMarkingPolicy::registration($storeId, (string)($gateway['terminal_key'] ?? ''),
            (string)($gateway['environment'] ?? 'unavailable'));
    }

    private function markProfile($storeId)
    {
        require_once DIR_SYSTEM . 'library/tbank/TbankMarkingPolicy.php';
        return \TbankMarkingPolicy::local($this->db, $storeId, 'payment_tbank_mark_profile');
    }

    private function markingContext(int $orderId, array $profile, array $source): array
    {
        require_once DIR_SYSTEM . 'library/tbank/TbankCatalogGtins.php';
        $products = $this->model_extension_payment_tbank->getOrderProductsWithTaxClass($orderId);
        $rules = \TbankMarkingPolicy::forPaidOrder($this->db, $products, $profile, $source['marking_rules'] ?? []);
        $gtins = \TbankCatalogGtins::forOrder($this->db, $products, $source['marking_gtins'] ?? []);
        $requireGtin = !empty($source['marking_gtin_required']) || !empty($profile['gtin_required']);
        return [$rules, $gtins, $requireGtin];
    }

    private function checkScannedMark(array $profile, $payment, array $items)
    {
        require_once DIR_SYSTEM . 'library/tbank/TbankMarkingCheck.php';
        $line = (int)($this->request->post['line'] ?? 0);
        require_once DIR_SYSTEM . 'library/tbank/TbankGtin.php';
        $code = \TbankGtin::scannerData(html_entity_decode((string)($this->request->post['code'] ?? ''), ENT_QUOTES, 'UTF-8'));
        $choices = array_column($items, null, 'order_product_id');
        if (!isset($choices[$line]) || !empty($choices[$line]['is_voucher']) || !\TbankMarkingCheck::validCode($code)) {
            throw new \RuntimeException('Выберите товар заказа и отсканируйте полный DataMatrix.');
        }
        \TbankGtin::assertMatch(['gtin' => $choices[$line]['mark_gtin'] ?? '',
            'problem' => $choices[$line]['mark_gtin_issue'] ?? ''], $code);
        $checker = new \TbankMarkingCheck($profile);
        $key = $checker->key($payment, $line, $code);
        $checks = $this->session->data['tbank_mark_checks'] ?? [];
        foreach ($checks as $k => $entry) {
            if ($entry['expires'] <= time()) {
                unset($checks[$k]);
            }
        }
        $entry = $checks[$key] ?? [];
        if (empty($entry['sector'])) {
            $authKey = hash('sha256', serialize([$profile['provider'] ?? '', $profile['login'] ?? '', $profile['password'] ?? '', $profile['group'] ?? '', $profile['integration'] ?? '']));
            $auth = $this->session->data['tbank_mark_auth'][$authKey] ?? [];
            $result = $checker->verify($code, $entry, $auth, (int)($choices[$line]['unit_price_kop'] ?? 0));
            $result['expires'] = isset($result['sector']) ? min(time() + \TbankMarkingCheck::TTL, $result['valid_until'] ?? PHP_INT_MAX)
                : ($entry['expires'] ?? time() + \TbankMarkingCheck::TTL);
            $entry = $result;
            $this->session->data['tbank_mark_auth'] = [$authKey => $auth];
            $checks[$key] = $entry;
        }
        $this->session->data['tbank_mark_checks'] = $checks;
        $this->sendJson(['success' => true, 'pending' => empty($entry['sector']), 'ttl' => $entry['expires'] - time()]);
    }

    private function parseMarkingJsonPost(bool $markingEnabled): array
    {
        require_once DIR_SYSTEM . 'library/tbank/TbankGtin.php';
        $markingMap = [];
        $rawMarking = trim((string)($this->request->post['marking_json'] ?? ''));
        if ($rawMarking === '') {
            return $markingMap;
        }
        if (!$markingEnabled) {
            throw new \RuntimeException('Для этого исходного чека ввод DataMatrix недоступен.');
        }
        $decodedMark = json_decode(html_entity_decode($rawMarking, ENT_QUOTES, 'UTF-8'), true);
        if (!is_array($decodedMark)) {
            throw new \RuntimeException('Не удалось прочитать коды DataMatrix. Откройте окно и повторите выбор.');
        }

        foreach ($decodedMark as $opKey => $entry) {
            $opId = (int)$opKey;
            if ($opId <= 0 || !is_array($entry)) {
                continue;
            }
            $codes = [];
            if (!empty($entry['codes']) && is_array($entry['codes'])) {
                foreach ($entry['codes'] as $c) {
                    $cleanCode = \TbankGtin::scannerData(trim((string)$c, " \t\r\n"));
                    if ($cleanCode !== '') {
                        $codes[] = $cleanCode;
                    }
                }
            }
            if (!empty($codes)) {
                $itemMark = ['codes' => array_values($codes)];
                $num = isset($entry['numerator']) ? (int)$entry['numerator'] : 0;
                $den = isset($entry['denominator']) ? (int)$entry['denominator'] : 0;
                if ($num > 0 && $den > 0 && $num < $den) {
                    $itemMark['numerator']   = $num;
                    $itemMark['denominator'] = $den;
                }
                $markingMap[$opId] = $itemMark;
            }
        }
        return $markingMap;
    }

    private function validateMarkingCountAgainstSelection(array $markingMap, array $selectedQtyMap): ?string
    {
        require_once DIR_SYSTEM . 'library/tbank/TbankMarkingCheck.php';
        $seen = [];
        foreach ($markingMap as $opId => $entry) {
            if (!isset($selectedQtyMap[$opId])) {
                return 'Код маркировки относится к позиции, которую вы не выбрали.';
            }
            $codes = (!empty($entry['codes']) && is_array($entry['codes'])) ? $entry['codes'] : [];
            $codesCount = count($codes);
            if ($codesCount <= 0) {
                continue;
            }
            foreach ($codes as $codeStr) {
                if (preg_match('/[А-Яа-яЁё]/u', (string)$codeStr)) {
                    return 'В коде маркировки DataMatrix (позиция #' . (int)$opId . ') обнаружена кириллица. Переключите раскладку клавиатуры на английскую (EN) и пересканируйте код.';
                }
                $identity = \TbankGtin::markIdentity($codeStr);
                if (isset($seen[$identity]) || !\TbankMarkingCheck::validCode($codeStr)) {
                    return 'Проверьте длину и уникальность кодов DataMatrix в выбранных позициях.';
                }
                $seen[$identity] = true;
            }
            $maxAllowed = max(1, (int)ceil((float)$selectedQtyMap[$opId]));
            if ($codesCount > $maxAllowed) {
                return 'Количество кодов маркировки DataMatrix (' . $codesCount . ') превышает выбранное количество товара (' . $maxAllowed . ' шт., позиция #' . (int)$opId . ').';
            }
        }
        return null;
    }

    private function storeSettings(): \TbankStoreSettings
    {
        if ($this->storeSettings === null) {
            require_once DIR_SYSTEM . 'library/tbank/TbankStoreSettings.php';
            $this->storeSettings = new \TbankStoreSettings($this->db, $this->config, 'payment_tbank');
        }
        return $this->storeSettings;
    }

    private function hasStoreSetting(int $storeId, string $key): bool
    {
        return $this->getStoreSettingValue($storeId, $key) !== null;
    }

    private function getStoreSettingValue(int $storeId, string $key, $default = null)
    {
        return $this->storeSettings()->value('payment_tbank', $storeId, $key, $default);
    }

    private function getStoreConfigValue(int $storeId, string $key, $default = null)
    {
        return $this->storeSettings()->value('config', $storeId, $key, $default);
    }

    private function resolveStoreBankCurrencySymbol(int $storeId = 0, array $tx = []): string
    {
        $bankMode = trim((string)($this->getStoreSettingValue($storeId, 'payment_tbank_bank_currency', 'RUB') ?: 'RUB'));
        $currencyCode = ($tx && $bankMode === 'store')
            ? strtoupper(trim((string)($this->getStoreConfigValue($storeId, 'config_currency', 'RUB') ?: 'RUB')))
            : 'RUB';
        $pricing = json_decode((string)($tx['pricing_json'] ?? ''), true);
        $recorded = $pricing['currency'] ?? '';
        if (is_string($recorded) && preg_match('/^[A-Z]{3}$/D', $recorded)) {
            $currencyCode = $recorded;
        }
        $symbol = trim((string)$this->currency->getSymbolRight($currencyCode) . (string)$this->currency->getSymbolLeft($currencyCode));
        if ($symbol !== '') {
            return $symbol;
        }
        return ($currencyCode === 'RUB' || $currencyCode === 'RUR') ? '₽' : $currencyCode;
    }

    private function getOrderStoreSetting(int $storeId, string $key): string
    {
        return trim((string)$this->getStoreSettingValue($storeId, $key, ''));
    }

    private function resolveOrderStoreBaseUrl(array $orderInfo): string
    {
        $storeUrl = trim((string)($orderInfo['store_url'] ?? ''));
        if ($storeUrl !== '') {
            if (defined('HTTPS_CATALOG') && HTTPS_CATALOG && stripos($storeUrl, 'http://') === 0) {
                $storeUrl = 'https://' . substr($storeUrl, 7);
            }
            return rtrim($storeUrl, '/');
        }
        $fallback = defined('HTTPS_CATALOG') && HTTPS_CATALOG ? HTTPS_CATALOG : HTTP_CATALOG;
        return rtrim((string)$fallback, '/');
    }

    private function mergeReturnedMarking(array $existingMap, array $newlyReturnedMap): array
    {
        $merged = [];
        foreach ($existingMap as $k => $entry) {
            if (is_array($entry) && !empty($entry['codes']) && is_array($entry['codes'])) {
                $merged[(string)$k] = ['codes' => array_values(array_unique(array_map('strval', $entry['codes'])))];
            }
        }
        foreach ($newlyReturnedMap as $k => $entry) {
            if (!is_array($entry) || empty($entry['codes']) || !is_array($entry['codes'])) {
                continue;
            }
            $key = (string)$k;
            $cur = $merged[$key]['codes'] ?? [];
            foreach ($entry['codes'] as $c) {
                $cs = trim((string)$c);
                if ($cs !== '' && !in_array($cs, $cur, true)) {
                    $cur[] = $cs;
                }
            }
            if (!empty($cur)) {
                $merged[$key] = ['codes' => $cur];
            }
        }
        return $merged;
    }

    private function stoppedOrderStatusIds(int $storeId): array
    {
        // A store may map successful and unsuccessful payments to the same order status.
        $stopped = [];
        $active = [0];
        foreach (['rejected', 'refunded'] as $name) {
            $stopped[] = (int)$this->getStoreSettingValue($storeId, 'payment_tbank_order_status_' . $name, 0);
        }
        foreach (['new', 'authorized', 'confirmed', 'partial_refund'] as $name) {
            $active[] = (int)$this->getStoreSettingValue($storeId, 'payment_tbank_order_status_' . $name, 0);
        }
        return array_diff($stopped, $active);
    }

    private function enrichTransactionsForUi(array $rows, bool $canSendClosing, int $defaultStoreId = 0, int $orderStatusId = 0): array
    {
        require_once DIR_SYSTEM . 'library/tbank/TbankPaymentState.php';
        require_once DIR_SYSTEM . 'library/tbank/TbankReceiptBuilder.php';
        $stoppedByStore = [];
        $reachedStatuses = null;
        $now       = time();
        $userToken = (string)($this->session->data['user_token'] ?? '');
        $out       = [];
        foreach ($rows as $row) {
            $status = strtoupper((string)($row['status'] ?? ''));
            $isHoldActive = in_array($status, ['AUTHORIZED', 'PARTIAL_REVERSED'], true);
            $holdInfo = [
                'is_hold_active'   => false,
                'is_expiring_soon' => false,
                'is_expired'       => false,
                'label'            => '',
            ];
            if ($isHoldActive) {
                $createdTs = strtotime((string)($row['date_added'] ?? ''));
                if ($createdTs !== false && $createdTs > 0) {
                    $deadline = $createdTs + 7 * 86400;
                    $diff     = $deadline - $now;
                    if ($diff <= 0) {
                        $holdInfo = [
                            'is_hold_active'   => true,
                            'is_expiring_soon' => true,
                            'is_expired'       => true,
                            'label'            => 'Срок холда истёк (7 дн.)',
                        ];
                    } else {
                        $totalHours = (int)floor($diff / 3600);
                        $remDays    = (int)floor($totalHours / 24);
                        $remHours   = $totalHours % 24;
                        $holdInfo = [
                            'is_hold_active'   => true,
                            'is_expiring_soon' => ($remDays < 2),
                            'is_expired'       => false,
                            'label'            => $remDays > 0
                                ? ('Холд: осталось ' . $remDays . ' дн. ' . $remHours . ' ч.')
                                : ('Холд: осталось ' . max(1, $remHours) . ' ч.'),
                        ];
                    }
                }
            }

            require_once DIR_SYSTEM . 'library/tbank/TbankClosingReceipt.php';
            $closingState = (string)($row['closing_receipt_state'] ?? '');
            $row['closing_review'] = \TbankClosingReceipt::canResolve($row);
            $row['fiscal_evidence_label'] = \TbankClosingReceipt::evidenceLabel($row, !empty($row['receipt_icons']));
            $row['closing_review_key'] = $row['closing_review'] ? \TbankClosingReceipt::reviewKey($row) : '';
            $closingSent = !empty($row['closing_receipt_sent']);
            $rowStoreId = isset($row['order_store_id']) ? (int)$row['order_store_id'] : $defaultStoreId;
            $rowCanClose = isset($row['order_store_id']) ? $this->isClosingReceiptAllowed($rowStoreId) : $canSendClosing;
            $prepayment = in_array($status, ['CONFIRMED', 'PARTIAL_REFUNDED'], true) ? TbankReceiptBuilder::recordedPrepayment($row) : null;
            $needsClosing = false;
            $closingReview = '';
            if (!$closingSent && $rowCanClose && $status === 'CONFIRMED' && $prepayment !== false) {
                try {
                    $gateway = $this->storeSettings()->gatewayOptions($rowStoreId, (string)$row['terminal_key']);
                    TbankReceiptBuilder::closingSource($row, (string)($gateway['terminal_key'] ?? ''));
                    $needsClosing = true;
                } catch (\RuntimeException $error) {
                    $closingReview = $error->getMessage();
                }
            }

            $isErrorOrCancel  = in_array($status, ['REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED', 'REVERSED', 'REFUNDED'], true);
            $reconcileReq     = !empty($row['reconcile_required']);
            $hasPendingSync   = trim((string)($row['order_sync_progress'] ?? '')) !== '';
            $txAmtModeUi      = strtolower(trim((string)($row['amount_mode'] ?? 'full')));
            $canReconcileOrd  = ($reconcileReq || $hasPendingSync)
                && $txAmtModeUi !== 'unverified_webhook'
                && (int)($row['amount'] ?? 0) > 0
                && in_array($status, ['AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'REFUNDED', 'REVERSED', 'PARTIAL_REVERSED', 'REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED'], true);

            $fiscalSummary = $closingReview;
            if ($row['closing_review']) {
                $needsClosing = false;
                $fiscalSummary = $closingState === 'accepted_review'
                    ? 'Банк сообщил об ошибке фискализации по платежу. Сверьте закрывающий чек в кассе.'
                    : ($closingState === 'accepted' ? 'Запрос принят банком. Подтвердите регистрацию закрывающего чека в кассе.'
                        : \TbankClosingReceipt::REVIEW_MESSAGE);
            } elseif ($closingState === 'cashbox_missing') {
                $fiscalSummary = \TbankClosingReceipt::cashboxMessage($row);
            } elseif ($closingState === 'verified') {
                $fiscalSummary = 'Выдачу закрывающего чека подтвердил менеджер по данным кассы.';
            } elseif ($closingSent) {
                $fiscalSummary = 'Запрос на закрывающий чек принят. Фискальный документ можно проверить в кассе.';
            } elseif ($isHoldActive && !empty($row['fiscal_receipt_json'])) {
                $fiscalSummary = 'Проверьте в кассе чек предоплаты на дату и время холда.';
            }
            $row['hold_info']           = $holdInfo;
            $row['closing_help'] = '';
            if ($status === 'PARTIAL_REFUNDED' && !$closingSent && !$row['closing_review'] && $closingState !== 'verified') {
                if ($prepayment !== false) {
                    $confirmed = (int)($row['confirmed_amount'] ?? 0);
                    $refunded = (int)($row['refunded_amount'] ?? 0);
                    $knownBalance = $prepayment === true && !$reconcileReq && empty($row['admin_refunded_pending'])
                        && $txAmtModeUi !== 'unverified_webhook' && $refunded > 0 && $refunded < $confirmed && $confirmed <= (int)$row['amount'];
                    $fiscalSummary = $knownBalance
                        ? 'Остаток платежа после возврата — ' . number_format(($confirmed - $refunded) / 100, 2, ',', ' ') . ' ' . $this->resolveStoreBankCurrencySymbol($rowStoreId, $row) . '.'
                        : 'Сверьте исходный чек, сумму возврата и остаток предоплаты.';
                    $demo = strcasecmp(substr((string)($row['terminal_key'] ?? ''), -4), 'DEMO') === 0;
                    $row['closing_help'] = $demo
                        ? 'Это DEMO-платёж. Реальный чек для него не требуется. После частичного возврата API Т-Банка недоступен для зачёта. В рабочем заказе проверьте чеки в кассе и при передаче товара оформите зачёт фактически использованной предоплаты.'
                        : 'API Т-Банка принимает закрывающий чек только в статусе CONFIRMED. Если товар передаётся в счёт оставшейся предоплаты, проверьте ранее выданные чеки. Если зачёт ещё не оформлен, проведите его по фактически переданным позициям через кассу. В сервисе «Чеки» проверьте доступные действия в Т-Бизнесе. Если отправка недоступна, обратитесь в поддержку сервиса.';
                }
            }
            $snapshot = json_decode((string)($row['fiscal_receipt_json'] ?? ''), true);
            if (!$closingSent && !$row['closing_review'] && !empty($snapshot['partial_prepayment']) && $status === 'CONFIRMED') {
                $row['closing_help'] = 'Сверьте доплату и переданные позиции. Касса должна оформить полный расчёт с фактическим зачётом аванса.';
            }
            unset($row['fiscal_receipt_json'], $row['sale_refund_receipt'], $row['closing_refund_receipt'], $row['refund_balance_json'],
                $row['fiscal_documents_json'], $row['fiscal_evidence_json'], $row['closing_receipt_ref'], $row['pricing_json']);
            $row['fiscal_summary']      = $fiscalSummary;
            $row['needs_closing']       = $needsClosing;
            $row['is_error_canceled']   = $isErrorOrCancel;
            $row['reconcile_required']  = $reconcileReq;
            $row['has_pending_sync']    = $hasPendingSync;
            $row['can_reconcile_order'] = $canReconcileOrd;
            if (!isset($stoppedByStore[$rowStoreId])) {
                $stoppedByStore[$rowStoreId] = $this->stoppedOrderStatusIds($rowStoreId);
            }
            $currentStatus = (int)($row['current_order_status_id'] ?? $orderStatusId);
            $orderStopped = in_array($currentStatus, $stoppedByStore[$rowStoreId], true);
            $trigger = 0;
            if ($needsClosing && $this->resolveClosingReceiptMode($rowStoreId) === 'auto_on_status') {
                $trigger = (int)$this->getStoreSettingValue($rowStoreId, 'payment_tbank_closing_receipt_status_id', 0);
            } elseif ($isHoldActive && ($row['pay_type'] ?? '') === 'T'
                && $this->getStoreSettingValue($rowStoreId, 'payment_tbank_pay_type', 'O') === 'T'
                && $this->getStoreSettingValue($rowStoreId, 'payment_tbank_auto_confirm_mode', 'manual') === 'auto_on_status') {
                $trigger = (int)$this->getStoreSettingValue($rowStoreId, 'payment_tbank_auto_confirm_status_id', 0);
            }
            $awaitingTrigger = false;
            if ($trigger > 0 && $currentStatus > 0 && $currentStatus !== $trigger) {
                if ($reachedStatuses === null) {
                    $reachedStatuses = $this->model_extension_payment_tbank->getReachedOrderStatuses(array_column($rows, 'order_id'));
                }
                $awaitingTrigger = empty($reachedStatuses[(int)$row['order_id']][$trigger]);
            }
            list($row['payment_tone'], $row['payment_label']) = \TbankPaymentState::describe($row, $prepayment, $closingReview !== '', $orderStopped, $awaitingTrigger);
            $row['order_url']           = $userToken !== ''
                ? $this->url->link('sale/order/info', 'user_token=' . $userToken . '&order_id=' . (int)($row['order_id'] ?? 0), true)
                : '';
            $out[] = $row;
        }
        return $out;
    }

    private function sendJson(array $payload): void
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        $this->response->addHeader('Content-Type: application/json; charset=utf-8');
        $this->response->addHeader('X-Content-Type-Options: nosniff');
        $this->response->addHeader('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        $this->response->setOutput(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
