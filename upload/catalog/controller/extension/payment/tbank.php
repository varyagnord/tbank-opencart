<?php
/**
 * Storefront & Real-Time Webhook Controller for T-Bank Acquiring API v2 (OpenCart 3.0.x)
 * Routes:
 * - extension/payment/tbank/pay
 * - extension/payment/tbank/confirmDeferred
 * - extension/payment/tbank/webhook (and alias /callback)
 * - extension/payment/tbank/checkStatus
 * - extension/payment/tbank/repay & /repayPay
 * - extension/payment/tbank/cards, /removeCard, /setDefaultCard (Saved Cards)
 * - extension/payment/tbank/success, /fail & /iframeReturn
 * - extension/payment/tbank/cronSync
 * - extension/payment/tbank/onOrderHistoryAfter (Event: catalog/model/checkout/order/addOrderHistory/after)
 * - extension/payment/tbank/onAccountOrderInfoAfter (Event: catalog/view/account/order_info/after)
 * - extension/payment/tbank/onAccountMenuAfter (Event: catalog/view/account/account/after)
 */

class ControllerExtensionPaymentTbank extends Controller
{
    /** @var array<int, bool> Re-entrancy guard per order_id */
    private static $closingReceiptInProgress = [];
    private $storeSettings;
    /**
     * Render checkout payment widget (Card / Saved Cards / SBP QR / T-Pay / Embedded iFrame).
     */
    public function index(): string
    {
        $this->load->language('extension/payment/tbank');
        $this->load->model('checkout/order');
        $this->load->model('extension/payment/tbank');

        $flowMode = (string)($this->config->get('payment_tbank_flow_mode') ?: 'immediate');
        if (!in_array($flowMode, ['immediate', 'deferred', 'stock_check'], true)) {
            $flowMode = 'immediate';
        }

        $stockShortages = [];
        if ($flowMode === 'stock_check') {
            $stockShortages = $this->model_extension_payment_tbank->checkCartStock($this->cart->getProducts());
        }
        $effectiveFlowMode = ($flowMode === 'deferred' || ($flowMode === 'stock_check' && !empty($stockShortages)))
            ? 'deferred'
            : 'immediate';

        $allowPayLater = $this->cfgBool('payment_tbank_allow_pay_later', false);

        $formMode = (string)($this->config->get('payment_tbank_form_mode') ?: 'redirect');
        if (!in_array($formMode, ['redirect', 'iframe'], true)) {
            $formMode = 'redirect';
        }

        $enableSavedCards = $this->cfgBool('payment_tbank_enable_saved_cards', false);
        $customerLogged   = $this->customer->isLogged();
        $savedCards       = [];
        $defaultSelectedCardId = 0;

        if ($enableSavedCards && $customerLogged && $effectiveFlowMode !== 'deferred') {
            $this->model_extension_payment_tbank->ensureSavedCardsTable();
            $activeTerminal = trim((string)$this->getStoreSettingValue((int)$this->config->get('config_store_id'), 'payment_tbank_terminal_key', ''));
            $rawCards = $this->model_extension_payment_tbank->getCustomerCards((int)$this->customer->getId(), $activeTerminal);
            foreach ($rawCards as $row) {
                $pan       = (string)($row['pan'] ?? '');
                $expRaw    = (string)($row['exp_date'] ?? '');
                $isExpired = self::isCardExpired($expRaw);
                $cardId    = (int)$row['card_id'];
                $isDefault = !empty($row['is_default']);
                $savedCards[] = [
                    'card_id'       => $cardId,
                    'pan'           => $pan,
                    'pan_short'     => self::formatMaskedPan($pan),
                    'brand'         => self::detectCardBrand($pan),
                    'exp_formatted' => self::formatExpDate($expRaw),
                    'is_expired'    => $isExpired,
                    'is_default'    => $isDefault,
                ];
                if (!$isExpired && $defaultSelectedCardId === 0) {
                    $defaultSelectedCardId = $cardId;
                } elseif (!$isExpired && $isDefault) {
                    $defaultSelectedCardId = $cardId;
                }
            }
        }

        $previewAmounts = [];
        $orderId        = (int)($this->session->data['order_id'] ?? 0);
        $orderInfo      = null;
        if ($orderId > 0) {
            $orderInfo = $this->model_checkout_order->getOrder($orderId) ?: null;
            if ($orderInfo) {
                foreach (['card', 'sbp_qr', 'tpay'] as $ch) {
                    $calc = $this->calculatePayableDetails($orderInfo, $ch);
                    $previewAmounts[$ch] = [
                        'amount_kop'   => $calc['final_kop'],
                        'formatted'    => $calc['final_formatted'],
                        'note'         => $calc['note'],
                        'fee_kop'      => $calc['fee_kop'],
                        'discount_kop' => $calc['discount_kop'],
                    ];
                }
            }
        }

        $selectedStore = (int)($orderInfo['store_id'] ?? $this->config->get('config_store_id'));
        $amount = $previewAmounts['card']['amount_kop'] ?? null;
        $channels = $this->getCheckoutChannels($selectedStore, $amount);
        [$enableCard, $enableSbpQr, $enableTpay] = array_values($channels);
        $defaultChannel = $enableCard ? 'card' : ($enableSbpQr ? 'sbp_qr' : 'tpay');
        $channelNotice = $this->checkoutChannelNotice($selectedStore, $amount, $channels);

        $defaultBtnLabel = ($effectiveFlowMode === 'deferred')
            ? (!empty($stockShortages) ? 'Оформить заказ на проверку' : 'Подтвердить заказ')
            : (!empty($previewAmounts[$defaultChannel]['formatted'])
                ? ('Оплатить ' . $previewAmounts[$defaultChannel]['formatted'])
                : $this->language->get('button_confirm'));

        $checkoutInstrRaw = trim((string)($this->config->has('payment_tbank_checkout_instruction') ? $this->config->get('payment_tbank_checkout_instruction') : ''));
        $checkoutInstrRendered = $checkoutInstrRaw !== ''
            ? $this->renderTemplateTags($checkoutInstrRaw, $orderInfo, $defaultChannel)
            : '';

        if (empty($this->session->data['tbank_checkout_csrf']) || strlen((string)$this->session->data['tbank_checkout_csrf']) < 16) {
            $this->session->data['tbank_checkout_csrf'] = bin2hex(random_bytes(16));
        }

        $data = [
            'flow_mode'                => $flowMode,
            'effective_flow_mode'      => $effectiveFlowMode,
            'deferred_reason'          => ($flowMode === 'stock_check' && !empty($stockShortages)) ? 'stock_check' : 'deferred',
            'stock_shortages'          => $stockShortages,
            'allow_pay_later'          => $allowPayLater,
            'checkout_instruction'     => $checkoutInstrRendered,
            'channel_notice'           => $channelNotice,
            'has_payable_channel'      => in_array(true, $channels, true),
            'preview_amounts'          => $previewAmounts,
            'preview_amounts_json'     => json_encode($previewAmounts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP),
            'default_channel'          => $defaultChannel,
            'payment_form_mode'        => $formMode,
            'enable_card'              => $enableCard,
            'enable_sbp_qr'            => $enableSbpQr,
            'enable_tpay'              => $enableTpay,
            'enable_saved_cards'       => $enableSavedCards,
            'customer_logged'          => $customerLogged,
            'saved_cards'              => $savedCards,
            'default_selected_card_id' => $defaultSelectedCardId,
            'pay_type'                 => (string)($this->config->get('payment_tbank_pay_type') ?: 'O'),
            'csrf_token'               => (string)$this->session->data['tbank_checkout_csrf'],
            'url_pay'                  => $this->url->link('extension/payment/tbank/pay', '', true),
            'url_confirm_deferred'     => $this->url->link('extension/payment/tbank/confirmDeferred', '', true),
            'url_status'               => $this->url->link('extension/payment/tbank/checkStatus', '', true),
            'url_success'              => $this->url->link('extension/payment/tbank/success', '', true),
            'url_manage_cards'         => $this->url->link('extension/payment/tbank/cards', '', true),
            'text_confirm'             => $defaultBtnLabel,
            'text_base_confirm'        => $this->language->get('button_confirm'),
        ];

        if ($effectiveFlowMode !== 'deferred') {
            $data += $this->checkoutUi($channels, $defaultChannel, 'tbank_channel');
        }

        return $this->load->view('extension/payment/tbank', $data);
    }

    /**
     * AJAX POST: Confirm order without immediate bank redirect (Deferred / Stock Check shortage / Pay Later).
     */
    public function confirmDeferred(): void
    {
        if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->respondPlain(405, 'METHOD_NOT_ALLOWED');
            return;
        }

        $sessionCsrf = (string)($this->session->data['tbank_checkout_csrf'] ?? '');
        $postedCsrf  = (string)($this->request->post['csrf_token'] ?? '');
        if ($sessionCsrf === '' || $postedCsrf === '' || !hash_equals($sessionCsrf, $postedCsrf)) {
            http_response_code(403);
            $this->sendJson(['success' => false, 'error' => 'Истекла сессия страницы оплаты. Обновите страницу и повторите попытку.']);
            return;
        }

        $orderId = (int)($this->session->data['order_id'] ?? 0);
        if ($orderId <= 0) {
            $this->sendJson(['success' => false, 'error' => 'Заказ не найден в текущей сессии.']);
            return;
        }

        $reason = (string)($this->request->post['reason'] ?? 'deferred');
        if (!in_array($reason, ['deferred', 'stock_check', 'pay_later'], true)) {
            $reason = 'deferred';
        }

        $this->load->model('checkout/order');
        $this->load->model('extension/payment/tbank');

        $orderInfo = $this->model_checkout_order->getOrder($orderId);
        if (!$orderInfo || ($orderInfo['payment_code'] ?? '') !== 'tbank') {
            http_response_code(403);
            $this->sendJson(['success' => false, 'error' => 'Заказ не принадлежит методу оплаты Т-Банк.']);
            return;
        }
        $orderStoreId = (int)($orderInfo['store_id'] ?? $this->config->get('config_store_id'));
        $isEnabled    = (bool)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_status', false)
            && $this->storeSettings()->allowsNewPayment($orderStoreId, (string)($this->request->server['HTTP_HOST'] ?? ''));
        if (!$isEnabled) {
            http_response_code(403);
            $this->sendJson(['success' => false, 'error' => 'Способ оплаты Т-Банк отключён в настройках магазина.']);
            return;
        }

        // Strict server-side authorization: prevent bypassing immediate payment when deferred / pay-later is disabled
        $flowMode = trim((string)$this->config->get('payment_tbank_flow_mode'));
        if (!in_array($flowMode, ['immediate', 'deferred', 'stock_check'], true)) {
            $flowMode = 'immediate';
        }
        $allowPayLater = $this->cfgBool('payment_tbank_allow_pay_later', false);
        $shortages     = [];

        if ($flowMode === 'deferred') {
            $reason = 'deferred';
        } elseif ($flowMode === 'stock_check') {
            $shortages = $this->model_extension_payment_tbank->checkCartStock($this->cart->getProducts());
            if (!empty($shortages)) {
                $reason = 'stock_check';
            } elseif ($allowPayLater && $reason === 'pay_later') {
                $reason = 'pay_later';
            } else {
                http_response_code(403);
                $this->sendJson(['success' => false, 'error' => 'Все товары в наличии — для этого заказа требуется оплата сразу.']);
                return;
            }
        } else {
            // immediate mode
            if ($allowPayLater && $reason === 'pay_later') {
                $reason = 'pay_later';
            } else {
                http_response_code(403);
                $this->sendJson(['success' => false, 'error' => 'Отложенная оплата отключена в настройках магазина.']);
                return;
            }
        }

        if ((int)$orderInfo['order_status_id'] === 0) {
            $deferredStatusId = (int)$this->config->get('payment_tbank_deferred_status_id');
            if ($deferredStatusId <= 0) {
                $deferredStatusId = (int)$this->config->get('payment_tbank_order_status_new') ?: 1;
            }

            if ($reason === 'stock_check') {
                $shortNames = [];
                foreach ($shortages as $sh) {
                    $shortNames[] = (string)$sh['name'] . ' (заказано ' . (int)$sh['requested'] . ', на складе ' . (int)$sh['available'] . ')';
                }
                $customerNote = 'Заказ оформлен с автоматическим переключением в отложенную оплату (проверка наличия товара менеджером).';
                $this->model_checkout_order->addOrderHistory($orderId, $deferredStatusId, $customerNote, true);
                if (!empty($shortNames)) {
                    $this->model_extension_payment_tbank->addSilentOrderHistory(
                        $orderId,
                        $deferredStatusId,
                        'Т-Банк (Контроль наличия): недостаточно остатков — ' . implode('; ', $shortNames) . '.'
                    );
                }
            } elseif ($reason === 'pay_later') {
                $allowedPayIds = $this->getAllowedPayStatusIds($orderStoreId);
                $canPayNow     = empty($allowedPayIds) || in_array($deferredStatusId, $allowedPayIds, true);
                $payLaterNote  = $canPayNow
                    ? 'Заказ оформлен покупателем с выбором «Оплатить позже». Оплата доступна в личном кабинете или по ссылке.'
                    : 'Заказ оформлен покупателем с выбором «Оплатить позже». Оплата станет доступна в личном кабинете и по ссылке после подтверждения заказа менеджером.';
                $this->model_checkout_order->addOrderHistory(
                    $orderId,
                    $deferredStatusId,
                    $payLaterNote,
                    true
                );
            } else {
                $this->model_checkout_order->addOrderHistory(
                    $orderId,
                    $deferredStatusId,
                    'Заказ оформлен с отложенной оплатой Т-Банк (ожидает подтверждения менеджером).',
                    true
                );
            }

            $this->model_extension_payment_tbank->addLog('INFO', 'DeferredOrderCreated', [
                'order_status_id' => $deferredStatusId,
                'reason'          => $reason,
            ], $orderId);
        }

        $this->sendJson([
            'success'  => true,
            'redirect' => str_replace('&amp;', '&', $this->url->link('checkout/success', '', true)),
        ]);
    }

    /**
     * AJAX POST: Initialize payment session via /v2/Init (+ optional /v2/Charge for saved cards, /v2/GetQr, or TinkoffPay).
     */
    public function pay(): void
    {
        if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->respondPlain(405, 'METHOD_NOT_ALLOWED');
            return;
        }

        // Strict CSRF protection for checkout payment initiation and 1-click saved card Charge
        $sessionCsrf = (string)($this->session->data['tbank_checkout_csrf'] ?? '');
        $postedCsrf  = (string)($this->request->post['csrf_token'] ?? '');
        if ($sessionCsrf === '' || $postedCsrf === '' || !hash_equals($sessionCsrf, $postedCsrf)) {
            http_response_code(403);
            $this->sendJson(['success' => false, 'error' => 'Истекла сессия страницы оплаты. Обновите страницу и повторите попытку.']);
            return;
        }

        $this->load->model('checkout/order');
        $this->load->model('extension/payment/tbank');

        $orderId = (int)($this->session->data['order_id'] ?? 0);
        if ($orderId <= 0) {
            $this->sendJson(['success' => false, 'error' => 'Заказ не найден в текущей сессии.']);
            return;
        }
        $orderInfo = $this->model_checkout_order->getOrder($orderId) ?: [];
        if (empty($orderInfo) || ($orderInfo['payment_code'] ?? '') !== 'tbank') {
            http_response_code(403);
            $this->sendJson(['success' => false, 'error' => 'Для текущего заказа не выбран способ оплаты Т-Банк.']);
            return;
        }
        $sessionPayCode = (string)($this->session->data['payment_method']['code'] ?? '');
        if ($sessionPayCode !== '' && $sessionPayCode !== 'tbank') {
            http_response_code(403);
            $this->sendJson(['success' => false, 'error' => 'В сессии выбран другой способ оплаты. Обновите страницу оформления заказа.']);
            return;
        }

        $orderStoreId = (int)($orderInfo['store_id'] ?? $this->config->get('config_store_id'));
        $isEnabled    = (bool)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_status', false)
            && $this->storeSettings()->allowsNewPayment($orderStoreId, (string)($this->request->server['HTTP_HOST'] ?? ''));
        if (!$isEnabled) {
            http_response_code(403);
            $this->sendJson(['success' => false, 'error' => 'Способ оплаты Т-Банк отключён в настройках магазина.']);
            return;
        }

        // Guard against double-click / parallel tabs paying an already paid order
        $settled = $this->getSettledCheckoutResult($orderId, false);
        if ($settled !== null) {
            $this->sendJson($settled);
            return;
        }

        // Guard against double-charging when a previous attempt (e.g. saved-card Charge without valid Amount
        // or timed-out/in-flight authorization) is still unsettled or awaiting bank/operator reconciliation.
        $blockingTx = $this->model_extension_payment_tbank->getBlockingUnsettledTransaction($orderId);
        if ($blockingTx !== null && !$this->operations()->pendingInit($orderId)) {
            $this->model_extension_payment_tbank->addLog('WARNING', 'PAY_BLOCKED_UNSETTLED_TX', [
                'order_id'            => $orderId,
                'blocking_payment_id' => (string)($blockingTx['payment_id'] ?? ''),
                'blocking_status'     => (string)($blockingTx['status'] ?? ''),
                'reconcile_required'  => !empty($blockingTx['reconcile_required']),
            ], $orderId, (string)($blockingTx['payment_id'] ?? ''));
            $this->sendJson([
                'success'            => false,
                'paid'               => false,
                'pending'            => true,
                'reconcile_required' => true,
                'payment_id'         => (string)($blockingTx['payment_id'] ?? ''),
                'status'             => strtoupper((string)($blockingTx['status'] ?? '')),
                'error'              => 'Предыдущая попытка оплаты по этому заказу ожидает подтверждения или сверки с банком. Повторная оплата заблокирована во избежание двойного списания.',
            ]);
            return;
        }

        $flowMode = (string)($this->config->get('payment_tbank_flow_mode') ?: 'immediate');
        if ($flowMode === 'deferred') {
            $this->sendJson(['success' => false, 'error' => 'Модуль настроен на отложенную оплату после проверки менеджером.']);
            return;
        }
        if ($flowMode === 'stock_check' && $this->cart->hasProducts()) {
            $shortages = $this->model_extension_payment_tbank->checkCartStock($this->cart->getProducts());
            if (!empty($shortages)) {
                $this->sendJson([
                    'success'        => false,
                    'stock_shortage' => true,
                    'error'          => 'Некоторых товаров не хватает на складе. Оформите заказ на проверку наличия для отложенной оплаты.',
                ]);
                return;
            }
        }

        $channel = (string)($this->request->post['channel'] ?? 'card');
        if (!in_array($channel, ['card', 'sbp_qr', 'tpay'], true)) {
            $channel = 'card';
        }

        $enableSavedCards = $this->cfgBool('payment_tbank_enable_saved_cards', false);
        $customerId       = $this->customer->isLogged() ? (int)$this->customer->getId() : 0;
        $orderCustomerId  = (int)($orderInfo['customer_id'] ?? 0);
        $savedCardId      = (int)($this->request->post['saved_card_id'] ?? 0);
        $wantSaveCard     = !empty($this->request->post['save_card']);

        // 1-Click Payment via Saved Card (Init + Charge) guarded by CSRF, order ownership & per-order advisory lock
        if ($channel === 'card' && $savedCardId > 0) {
            if (!$enableSavedCards || $customerId <= 0 || ($orderCustomerId > 0 && $orderCustomerId !== $customerId)) {
                http_response_code(403);
                $this->sendJson(['success' => false, 'error' => 'Оплата сохранённой картой доступна только авторизованному владельцу заказа.']);
                return;
            }
            $this->model_extension_payment_tbank->ensureSavedCardsTable();
            $activeTerminal = trim((string)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_terminal_key', ''));
            $card = $this->model_extension_payment_tbank->getCustomerCard($savedCardId, $customerId, $activeTerminal);
            if (!$card || empty($card['rebill_id'])) {
                $this->sendJson([
                    'success'              => false,
                    'fallback_to_new_card' => true,
                    'error'                => 'Выбранная карта не найдена или была отвязана. Переключаем на ввод новой карты.',
                ]);
                return;
            }
            if (self::isCardExpired((string)($card['exp_date'] ?? ''))) {
                $this->sendJson([
                    'success'              => false,
                    'fallback_to_new_card' => true,
                    'error'                => 'Срок действия выбранной карты истёк. Введите данные новой карты или выберите другой способ оплаты.',
                ]);
                return;
            }

            $payLockKey = 'tbank_pay_' . $orderId;
            if (!$this->model_extension_payment_tbank->acquireAdvisoryLock($payLockKey, 10)) {
                $this->sendJson([
                    'success' => false,
                    'error'   => 'Платёж по этому заказу уже обрабатывается. Подождите несколько секунд и обновите страницу.',
                ]);
                return;
            }

            try {
                // Re-check inside lock so concurrent tabs/double-clicks can never trigger two Charges
                $settled = $this->getSettledCheckoutResult($orderId, false);
                if ($settled !== null) {
                    $this->sendJson($settled);
                    return;
                }
                if (!$this->reconcileCheckoutIntent($orderId, $orderStoreId)) {
                    $this->sendJson($this->initAwaitingLookup());
                    return;
                }
                $blockingTxLocked = $this->model_extension_payment_tbank->getBlockingUnsettledTransaction($orderId);
                if ($blockingTxLocked !== null) {
                    $this->model_extension_payment_tbank->addLog('WARNING', 'PAY_BLOCKED_UNSETTLED_TX', [
                        'order_id'            => $orderId,
                        'blocking_payment_id' => (string)($blockingTxLocked['payment_id'] ?? ''),
                        'blocking_status'     => (string)($blockingTxLocked['status'] ?? ''),
                        'reconcile_required'  => !empty($blockingTxLocked['reconcile_required']),
                        'inside_lock'         => true,
                        'channel'             => 'saved_card',
                    ], $orderId, (string)($blockingTxLocked['payment_id'] ?? ''));
                    $this->sendJson([
                        'success'            => false,
                        'paid'               => false,
                        'pending'            => true,
                        'reconcile_required' => true,
                        'payment_id'         => (string)($blockingTxLocked['payment_id'] ?? ''),
                        'status'             => strtoupper((string)($blockingTxLocked['status'] ?? '')),
                        'error'              => 'Предыдущая попытка оплаты по этому заказу ожидает подтверждения или сверки с банком. Повторное списание с сохранённой карты заблокировано.',
                    ]);
                    return;
                }

                $initRes = $this->initOrderPayment($orderId, 'card', [
                    'saved_charge' => true,
                    'customer_key' => (string)$card['customer_key'],
                ]);
                if (empty($initRes['success']) || empty($initRes['payment_id'])) {
                    $this->sendJson($initRes);
                    return;
                }

                $this->chargeSavedCard($orderId, $orderStoreId, $card, $savedCardId, $initRes, false);
                return;
            } finally {
                $this->model_extension_payment_tbank->releaseAdvisoryLock($payLockKey);
            }
        }

        $initOptions = [];
        if ($channel === 'card' && $wantSaveCard && $enableSavedCards && $customerId > 0) {
            $initOptions['save_card']    = true;
            $initOptions['customer_key'] = $this->buildCustomerKey($customerId, $orderStoreId);
        }

        // Prevent concurrent double-click / double-Init races on non-1-Click payments
        $payLockKey = 'tbank_pay_' . $orderId;
        if (!$this->model_extension_payment_tbank->acquireAdvisoryLock($payLockKey, 5)) {
            $this->sendJson(['success' => false, 'error' => 'Оплата по этому заказу уже создаётся. Подождите пару секунд и повторите.']);
            return;
        }
        try {
            $settled = $this->getSettledCheckoutResult($orderId, false);
            if ($settled !== null) {
                $this->sendJson($settled);
                return;
            }
            if (!$this->reconcileCheckoutIntent($orderId, $orderStoreId)) {
                $this->sendJson($this->initAwaitingLookup());
                return;
            }
            $blockingTxLocked = $this->model_extension_payment_tbank->getBlockingUnsettledTransaction($orderId);
            if ($blockingTxLocked !== null) {
                $this->model_extension_payment_tbank->addLog('WARNING', 'PAY_BLOCKED_UNSETTLED_TX', [
                    'order_id'            => $orderId,
                    'blocking_payment_id' => (string)($blockingTxLocked['payment_id'] ?? ''),
                    'blocking_status'     => (string)($blockingTxLocked['status'] ?? ''),
                    'reconcile_required'  => !empty($blockingTxLocked['reconcile_required']),
                    'inside_lock'         => true,
                    'channel'             => $channel,
                ], $orderId, (string)($blockingTxLocked['payment_id'] ?? ''));
                $this->sendJson([
                    'success'            => false,
                    'paid'               => false,
                    'pending'            => true,
                    'reconcile_required' => true,
                    'payment_id'         => (string)($blockingTxLocked['payment_id'] ?? ''),
                    'status'             => strtoupper((string)($blockingTxLocked['status'] ?? '')),
                    'error'              => 'Предыдущая попытка оплаты по этому заказу ожидает подтверждения или сверки с банком. Повторная оплата заблокирована во избежание двойного списания.',
                ]);
                return;
            }
            $result = $this->initOrderPayment($orderId, $channel, $initOptions);
        } finally {
            $this->model_extension_payment_tbank->releaseAdvisoryLock($payLockKey);
        }

        $this->scheduleSilentCertMaintenance();
        $this->sendJson($result);
    }

    /**
     * Signed Direct / Repeat Payment landing page from Customer Account, Email, or Manager Link.
     * Renders a standalone responsive Order Summary with itemized breakdown and channel selection (Card / SBP QR / T-Pay).
     */
    public function repay(): void
    {
        $orderId = (int)($this->request->get['order_id'] ?? 0);
        $sig     = (string)($this->request->get['sig'] ?? '');

        if ($orderId <= 0) {
            $this->renderPayStatusPage('Ссылка недоступна', 'Оплата по данной ссылке сейчас недоступна. Обратитесь к менеджеру магазина.');
            return;
        }

        $this->load->model('checkout/order');
        $this->load->model('extension/payment/tbank');
        $orderInfo = $this->model_checkout_order->getOrder($orderId);

        if (!$orderInfo || ($orderInfo['payment_code'] ?? '') !== 'tbank') {
            $this->renderPayStatusPage('Заказ не найден', 'Заказ не найден или оформлен с другим способом оплаты.');
            return;
        }

        $orderStoreId = (int)($orderInfo['store_id'] ?? 0);
        $secretKey    = trim((string)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_secret_key', ''));
        $isEnabled    = (bool)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_status', false)
            && $this->storeSettings()->allowsNewPayment($orderStoreId, (string)($this->request->server['HTTP_HOST'] ?? ''));
        if ($secretKey === '' || !$isEnabled) {
            $this->renderPayStatusPage('Ссылка недоступна', 'Оплата по данной ссылке сейчас недоступна. Обратитесь к менеджеру магазина.');
            return;
        }

        if (!$this->verifyPayLink($orderInfo, $orderStoreId, $sig)) {
            $this->respondPlain(403, 'INVALID_SIGNATURE');
            return;
        }

        $latestTx = $this->model_extension_payment_tbank->getPrimaryTransactionByOrderId($orderId);
        $access   = $this->evaluateOrderPayAccess($orderInfo, $latestTx, $orderStoreId);
        if (!$access['allowed']) {
            $this->renderPayStatusPage($access['title'], $access['message']);
            return;
        }

        $this->rememberRepayOrder($orderId);
        if (empty($this->session->data['tbank_repay_csrf']) || strlen((string)$this->session->data['tbank_repay_csrf']) < 16) {
            $this->session->data['tbank_repay_csrf'] = bin2hex(random_bytes(16));
        }

        $products = $this->model_extension_payment_tbank->getOrderProducts($orderId);
        $totals   = $this->model_extension_payment_tbank->getOrderTotals($orderId);
        $this->renderRepayPage($orderInfo, $products, $totals, $sig, (string)$this->session->data['tbank_repay_csrf']);
    }

    /**
     * AJAX POST: Initialize payment session from standalone Signed Order Summary / Repay page.
     */
    public function repayPay(): void
    {
        if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->respondPlain(405, 'METHOD_NOT_ALLOWED');
            return;
        }

        $sessionCsrf = (string)($this->session->data['tbank_repay_csrf'] ?? '');
        $postedCsrf  = (string)($this->request->post['csrf_token'] ?? '');
        if ($sessionCsrf === '' || !hash_equals($sessionCsrf, $postedCsrf)) {
            $this->sendJson(['success' => false, 'error' => 'Истекла сессия страницы. Обновите страницу и повторите.']);
            return;
        }

        $orderId = (int)($this->request->post['order_id'] ?? 0);
        $sig     = (string)($this->request->post['sig'] ?? '');
        $channel = (string)($this->request->post['channel'] ?? 'card');

        if (!in_array($channel, ['card', 'sbp_qr', 'tpay'], true)) {
            $channel = 'card';
        }
        if ($orderId <= 0) {
            $this->sendJson(['success' => false, 'error' => 'Оплата по данной ссылке сейчас недоступна.']);
            return;
        }

        $this->load->model('checkout/order');
        $this->load->model('extension/payment/tbank');
        $orderInfo = $this->model_checkout_order->getOrder($orderId);
        if (!$orderInfo || ($orderInfo['payment_code'] ?? '') !== 'tbank') {
            $this->sendJson(['success' => false, 'error' => 'Заказ не найден.']);
            return;
        }

        $orderStoreId = (int)($orderInfo['store_id'] ?? 0);
        $secretKey    = trim((string)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_secret_key', ''));
        $isEnabled    = (bool)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_status', false)
            && $this->storeSettings()->allowsNewPayment($orderStoreId, (string)($this->request->server['HTTP_HOST'] ?? ''));
        if ($secretKey === '' || !$isEnabled) {
            $this->sendJson(['success' => false, 'error' => 'Оплата по данной ссылке сейчас недоступна.']);
            return;
        }

        if (!$this->verifyPayLink($orderInfo, $orderStoreId, $sig)) {
            $this->sendJson(['success' => false, 'error' => 'Недействительная подпись ссылки.']);
            return;
        }

        $latestTx = $this->model_extension_payment_tbank->getPrimaryTransactionByOrderId($orderId);
        $access   = $this->evaluateOrderPayAccess($orderInfo, $latestTx, $orderStoreId);
        if (!$access['allowed']) {
            $resp = [
                'success' => false,
                'error'   => $access['message'] ?: 'Оплата заказа сейчас недоступна.',
            ];
            if (!empty($access['reconcile_required'])) {
                $resp['paid']               = false;
                $resp['pending']            = true;
                $resp['reconcile_required'] = true;
                $resp['payment_id']         = (string)($access['payment_id'] ?? '');
            }
            $this->sendJson($resp);
            return;
        }

        $this->rememberRepayOrder($orderId);

        $enableSavedCards = $this->hasStoreSetting($orderStoreId, 'payment_tbank_enable_saved_cards')
            ? (bool)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_enable_saved_cards', false)
            : false;
        $customerId       = $this->customer->isLogged() ? (int)$this->customer->getId() : 0;
        $orderCustomerId  = (int)($orderInfo['customer_id'] ?? 0);
        $isOrderOwner     = ($customerId > 0 && $orderCustomerId > 0 && $customerId === $orderCustomerId);
        $savedCardId      = (int)($this->request->post['saved_card_id'] ?? 0);
        $wantSaveCard     = !empty($this->request->post['save_card']);

        // 1-Click Saved Card payment on /repay (strictly for the logged-in owner of this order + advisory lock)
        if ($channel === 'card' && $savedCardId > 0) {
            if (!$enableSavedCards || !$isOrderOwner) {
                $this->sendJson([
                    'success'              => false,
                    'fallback_to_new_card' => true,
                    'error'                => 'Оплата сохранённой картой доступна только авторизованному владельцу заказа.',
                ]);
                return;
            }
            $this->model_extension_payment_tbank->ensureSavedCardsTable();
            $activeTerminal = trim((string)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_terminal_key', ''));
            $card = $this->model_extension_payment_tbank->getCustomerCard($savedCardId, $customerId, $activeTerminal);
            if (!$card || empty($card['rebill_id'])) {
                $this->sendJson([
                    'success'              => false,
                    'fallback_to_new_card' => true,
                    'error'                => 'Выбранная карта не найдена или была отвязана. Переключаем на ввод новой карты.',
                ]);
                return;
            }
            if (self::isCardExpired((string)($card['exp_date'] ?? ''))) {
                $this->sendJson([
                    'success'              => false,
                    'fallback_to_new_card' => true,
                    'error'                => 'Срок действия выбранной карты истёк. Выберите другую карту или введите новую.',
                ]);
                return;
            }

            $payLockKey = 'tbank_pay_' . $orderId;
            if (!$this->model_extension_payment_tbank->acquireAdvisoryLock($payLockKey, 10)) {
                $this->sendJson([
                    'success' => false,
                    'error'   => 'Платёж по этому заказу уже обрабатывается. Подождите несколько секунд и обновите страницу.',
                ]);
                return;
            }

            try {
                $settled = $this->getSettledCheckoutResult($orderId, true);
                if ($settled !== null) {
                    $this->sendJson($settled);
                    return;
                }
                if (!$this->reconcileCheckoutIntent($orderId, $orderStoreId)) {
                    $this->sendJson($this->initAwaitingLookup());
                    return;
                }
                $blockingTxLocked = $this->model_extension_payment_tbank->getBlockingUnsettledTransaction($orderId);
                if ($blockingTxLocked !== null) {
                    $this->model_extension_payment_tbank->addLog('WARNING', 'REPAY_BLOCKED_UNSETTLED_TX', [
                        'order_id'            => $orderId,
                        'blocking_payment_id' => (string)($blockingTxLocked['payment_id'] ?? ''),
                        'blocking_status'     => (string)($blockingTxLocked['status'] ?? ''),
                        'reconcile_required'  => !empty($blockingTxLocked['reconcile_required']),
                        'inside_lock'         => true,
                        'channel'             => 'saved_card',
                    ], $orderId, (string)($blockingTxLocked['payment_id'] ?? ''));
                    $this->sendJson([
                        'success'            => false,
                        'paid'               => false,
                        'pending'            => true,
                        'reconcile_required' => true,
                        'payment_id'         => (string)($blockingTxLocked['payment_id'] ?? ''),
                        'status'             => strtoupper((string)($blockingTxLocked['status'] ?? '')),
                        'error'              => 'Предыдущая попытка оплаты по этому заказу ожидает подтверждения или сверки с банком. Повторное списание с сохранённой карты заблокировано.',
                    ]);
                    return;
                }

                $initRes = $this->initOrderPayment($orderId, 'card', [
                    'saved_charge' => true,
                    'force_redirect' => true,
                    'is_repay'       => true,
                    'customer_key'   => (string)$card['customer_key'],
                ]);
                if (empty($initRes['success']) || empty($initRes['payment_id'])) {
                    $this->sendJson($initRes);
                    return;
                }

                $this->chargeSavedCard($orderId, $orderStoreId, $card, $savedCardId, $initRes, true);
                return;
            } finally {
                $this->model_extension_payment_tbank->releaseAdvisoryLock($payLockKey);
            }
        }

        $initOptions = ['force_redirect' => true, 'is_repay' => true];
        if ($channel === 'card' && $wantSaveCard && $enableSavedCards && $isOrderOwner) {
            $initOptions['save_card']    = true;
            $initOptions['customer_key'] = $this->buildCustomerKey($customerId, $orderStoreId);
        }

        // Prevent concurrent double-click / double-Init races on /repay
        $payLockKey = 'tbank_pay_' . $orderId;
        if (!$this->model_extension_payment_tbank->acquireAdvisoryLock($payLockKey, 5)) {
            $this->sendJson(['success' => false, 'error' => 'Оплата по этому заказу уже создаётся. Подождите пару секунд и повторите.']);
            return;
        }
        try {
            $settled = $this->getSettledCheckoutResult($orderId, true);
            if ($settled !== null) {
                $this->sendJson($settled);
                return;
            }
            if (!$this->reconcileCheckoutIntent($orderId, $orderStoreId)) {
                $this->sendJson($this->initAwaitingLookup());
                return;
            }
            $blockingTxLocked = $this->model_extension_payment_tbank->getBlockingUnsettledTransaction($orderId);
            if ($blockingTxLocked !== null) {
                $this->model_extension_payment_tbank->addLog('WARNING', 'REPAY_BLOCKED_UNSETTLED_TX', [
                    'order_id'            => $orderId,
                    'blocking_payment_id' => (string)($blockingTxLocked['payment_id'] ?? ''),
                    'blocking_status'     => (string)($blockingTxLocked['status'] ?? ''),
                    'reconcile_required'  => !empty($blockingTxLocked['reconcile_required']),
                    'inside_lock'         => true,
                    'channel'             => $channel,
                ], $orderId, (string)($blockingTxLocked['payment_id'] ?? ''));
                $this->sendJson([
                    'success'            => false,
                    'paid'               => false,
                    'pending'            => true,
                    'reconcile_required' => true,
                    'payment_id'         => (string)($blockingTxLocked['payment_id'] ?? ''),
                    'status'             => strtoupper((string)($blockingTxLocked['status'] ?? '')),
                    'error'              => 'Предыдущая попытка оплаты по этому заказу ожидает подтверждения или сверки с банком. Повторная оплата заблокирована во избежание двойного списания.',
                ]);
                return;
            }
            $result = $this->initOrderPayment($orderId, $channel, $initOptions);
        } finally {
            $this->model_extension_payment_tbank->releaseAdvisoryLock($payLockKey);
        }

        $this->scheduleSilentCertMaintenance();
        $this->sendJson($result);
    }

    /**
     * Compatibility alias for T-Bank NotificationURL (/callback -> /webhook).
     */
    public function callback(): void
    {
        $this->webhook();
    }

    /**
     * Real-Time Webhook Handler (NotificationURL)
     * Endpoints:
     *   https://your-shop.ru/index.php?route=extension/payment/tbank/webhook
     *   https://your-shop.ru/index.php?route=extension/payment/tbank/callback
     */
    public function webhook(): void
    {
        if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->respondPlain(405, 'METHOD_NOT_ALLOWED');
            return;
        }

        $this->load->model('checkout/order');
        $this->load->model('extension/payment/tbank');

        // Cap body size at 256 KB to defend against memory exhaustion; preserve 64-bit IDs on 32-bit PHP
        $rawBody = (string)file_get_contents('php://input', false, null, 0, 262144);
        $payload = json_decode($rawBody, true, 512, JSON_BIGINT_AS_STRING);
        if (!is_array($payload)) {
            $payload = $this->request->post;
        }

        if (!is_array($payload) || empty($payload['TerminalKey']) || !is_string($payload['TerminalKey'])
            || empty($payload['Token']) || !is_string($payload['Token']) || empty($payload['PaymentId'])
            || (!is_string($payload['PaymentId']) && !is_int($payload['PaymentId']))
            || (array_key_exists('OrderId', $payload) && !is_string($payload['OrderId']) && !is_int($payload['OrderId']))
            || (isset($payload['Status']) && !is_string($payload['Status']))) {
            $this->respondPlain(400, 'BAD_REQUEST');
            return;
        }

        $status = strtoupper(trim((string)($payload['Status'] ?? '')));
        $paymentId = $status === 'RECEIPT' ? (string)$payload['PaymentId'] : trim((string)$payload['PaymentId']);
        if (!preg_match('/\A[0-9]{1,32}\z/', $paymentId)) {
            $this->respondPlain(400, 'INVALID_PAYMENT_ID');
            return;
        }

        // Multi-store safe: resolve target order's store_id so secondary stores verify against their own TerminalKey/SecretKey
        $webhookStoreId = (int)$this->config->get('config_store_id');
        $preTx          = $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId);
        $preOrderId     = $preTx ? (int)($preTx['order_id'] ?? 0) : (int)explode('_', (string)($payload['OrderId'] ?? ''))[0];
        if ($preOrderId > 0) {
            $preOrder = $this->model_checkout_order->getOrder($preOrderId);
            if ($preOrder && isset($preOrder['store_id'])) {
                $webhookStoreId = (int)$preOrder['store_id'];
            }
        }

        $incomingTerminal = (string)$payload['TerminalKey'];
        $expectedTerminal = $preTx ? (string)($preTx['terminal_key'] ?? '')
            : trim((string)$this->getStoreSettingValue($webhookStoreId, 'payment_tbank_terminal_key', ''));
        if ($expectedTerminal === '' || !hash_equals($expectedTerminal, $incomingTerminal)) {
            $this->model_extension_payment_tbank->addLog('ERROR', 'WEBHOOK_TERMINAL_MISMATCH', [
                'payment_id' => $paymentId, 'store_id' => $webhookStoreId, 'status' => $status,
            ], null, $paymentId);
            $this->respondPlain(403, 'TERMINAL_MISMATCH');
            return;
        }

        try {
            $api = $this->createApiClient($webhookStoreId, $expectedTerminal);
        } catch (\RuntimeException $error) {
            $this->respondPlain(503, 'MODULE_NOT_CONFIGURED');
            return;
        }

        // 2. Validate SHA-256 Token signature (timing-safe) BEFORE persisting payload logs
        if (!$api->verifyToken($payload)) {
            $context = ['payment_id' => $paymentId, 'status' => $status];
            if ($status !== 'RECEIPT') {
                $context['order_id'] = (string)($payload['OrderId'] ?? '');
            }
            $this->model_extension_payment_tbank->addLog('ERROR', 'WEBHOOK_INVALID_TOKEN', $context, null, $paymentId);
            $this->respondPlain(403, 'INVALID_TOKEN');
            return;
        }

        if ($status === 'RECEIPT') {
            if ($this->model_extension_payment_tbank->ensureClosingReceiptColumn() === false) {
                $this->respondPlain(503, 'FISCAL_STORAGE_UNAVAILABLE');
                return;
            }
            $lock = 'tbank_wh_' . substr($paymentId, 0, 32);
            if (!$this->model_extension_payment_tbank->acquireAdvisoryLock($lock, 5)) {
                $this->respondPlain(503, 'PAYMENT_BUSY');
                return;
            }
            try {
                $tx = $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId);
                $this->handleFiscalNotification($payload, $paymentId, $tx);
            } catch (\Throwable $error) {
                $this->respondPlain(503, 'FISCAL_STORAGE_UNAVAILABLE');
            } finally {
                $this->model_extension_payment_tbank->releaseAdvisoryLock($lock);
            }
            return;
        }

        // Log authenticated payment webhook only (masked automatically by model->addLog)
        $this->model_extension_payment_tbank->addLog('INFO', 'WEBHOOK_IN', $payload, null, $paymentId);

        $webhookAmountKop = TbankApi::extractGatewayAmountKop($payload);
        $amount           = $webhookAmountKop ?? 0;

        // Acquire per-PaymentId MySQL advisory lock to prevent concurrent duplicate webhook race conditions
        $lockKey = 'tbank_wh_' . substr($paymentId, 0, 32);
        $locked  = $this->model_extension_payment_tbank->acquireAdvisoryLock($lockKey, 5);
        if (!$locked) {
            $this->model_extension_payment_tbank->addLog('WARNING', 'WEBHOOK_LOCK_BUSY', [
                'payment_id' => $paymentId,
                'status'     => $status,
            ], null, $paymentId);
            $this->respondPlain(503, 'LOCK_BUSY');
            return;
        }
        try {
            if ($this->model_extension_payment_tbank->ensureClosingReceiptColumn() === false) {
                $this->respondPlain(503, 'SCHEMA_UPGRADE_REQUIRED');
                return;
            }
            $tx            = $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId);
            if ($tx && ($tx['pay_type'] ?? '') === 'T' && !TbankApi::hasHoldAccounting($tx)) {
                $this->respondPlain(503, 'SCHEMA_UPGRADE_REQUIRED');
                return;
            }
            $txMissingInDb = false;

            if (!$tx) {
                $rawOrderId = (string)($payload['OrderId'] ?? '');
                $orderId    = (int)explode('_', $rawOrderId)[0];
                if ($orderId <= 0) {
                    $this->respondPlain(404, 'ORDER_NOT_FOUND');
                    return;
                }
                $orderExists = $this->model_checkout_order->getOrder($orderId);
                if (!$orderExists) {
                    $this->respondPlain(404, 'ORDER_NOT_FOUND');
                    return;
                }
                // Guard against cross-store shared terminal accidents: only accept orders placed via T-Bank
                if (($orderExists['payment_code'] ?? '') !== 'tbank') {
                    $this->model_extension_payment_tbank->addLog('ERROR', 'WEBHOOK_ORDER_PAYMENT_MISMATCH', [
                        'order_id'     => $orderId,
                        'payment_code' => (string)($orderExists['payment_code'] ?? ''),
                        'payment_id'   => $paymentId,
                    ], $orderId, $paymentId);
                    $this->respondPlain(404, 'ORDER_PAYMENT_MISMATCH');
                    return;
                }

                // Security & T-Bank reconciliation requirement: a valid Token proves message authenticity,
                // NOT that the amount/terms match an initiated local payment attempt. Without a saved local
                // transaction record, NEVER confirm or change OpenCart order status — quarantine for reconciliation!
                $expectedOrderKop = (int)round((float)($orderExists['total'] ?? 0) * $this->resolveBankRate((int)($orderExists['store_id'] ?? 0)) * 100);
                $this->model_extension_payment_tbank->createTransaction([
                    'order_id'        => $orderId,
                    'tbank_order_id'  => $rawOrderId !== '' ? $rawOrderId : (string)$orderId,
                    'payment_id'      => $paymentId,
                    'terminal_key'    => $expectedTerminal,
                    'pay_type'        => (string)($this->getStoreSettingValue($webhookStoreId, 'payment_tbank_pay_type', 'O') ?: 'O'),
                    'payment_channel' => 'card',
                    'amount'          => 0,
                    'fee_amount'      => 0,
                    'amount_mode'     => 'unverified_webhook',
                    'status'          => 'NEW',
                    'payment_url'     => '',
                ], true);
                $this->model_extension_payment_tbank->updateTransaction($paymentId, [
                    'reconcile_required' => 1,
                    'error_code'         => (string)($payload['ErrorCode'] ?? '0'),
                ]);
                $this->model_extension_payment_tbank->addLog('WARNING', 'WEBHOOK_UNKNOWN_TX_HOLD', [
                    'payment_id'         => $paymentId,
                    'order_id'           => $orderId,
                    'bank_status'        => $status,
                    'received_amount'    => $amount,
                    'expected_order_kop' => $expectedOrderKop,
                    'reason'             => 'missing_local_payment_attempt',
                ], $orderId, $paymentId);

                $curOcStatusId = (int)($orderExists['order_status_id'] ?? 0);
                if ($curOcStatusId > 0 && !$this->model_extension_payment_tbank->hasOrderHistoryWithMarker($orderId, $paymentId, 'неизвестная попытка оплаты')) {
                    $this->model_extension_payment_tbank->addSilentOrderHistory(
                        $orderId,
                        $curOcStatusId,
                        sprintf(
                            'Т-Банк (требуется ручная сверка · неизвестная попытка оплаты · PaymentId: %s): получен подписанный вебхук %s на %.2f, локальная запись Init отсутствует — статус заказа не изменён.',
                            $paymentId,
                            $status,
                            $amount / 100
                        )
                    );
                }

                $this->respondPlain(200, 'OK');
                return;
            }

            $orderId = (int)$tx['order_id'];

            if (!hash_equals((string)($tx['terminal_key'] ?? ''), $expectedTerminal)
                || (isset($payload['OrderId']) && !hash_equals((string)($tx['tbank_order_id'] ?? ''), (string)$payload['OrderId']))) {
                $this->model_extension_payment_tbank->addLog('ERROR', 'WEBHOOK_PAYMENT_IDENTITY_MISMATCH', ['status' => $status], $orderId, $paymentId);
                $this->respondPlain(403, 'PAYMENT_IDENTITY_MISMATCH');
                return;
            }

            // Guard: previously quarantined unknown-tx rows MUST remain held for reconciliation even on webhook retries
            $txAmountMode = strtolower(trim((string)($tx['amount_mode'] ?? 'full')));
            $txAmountKop  = (int)($tx['amount'] ?? 0);
            if ($txAmountMode === 'unverified_webhook' || $txAmountKop <= 0) {
                $this->model_extension_payment_tbank->updateTransaction($paymentId, ['reconcile_required' => 1]);
                $this->model_extension_payment_tbank->addLog('WARNING', 'WEBHOOK_UNKNOWN_TX_HOLD', [
                    'payment_id'      => $paymentId,
                    'order_id'        => $orderId,
                    'bank_status'     => $status,
                    'received_amount' => $amount,
                    'amount_mode'     => $txAmountMode,
                    'reason'          => 'unverified_local_attempt_held',
                ], $orderId, $paymentId);
                $this->respondPlain(200, 'OK');
                return;
            }

            $storedStatus = strtoupper((string)($tx['status'] ?? ''));
            if (!$txMissingInDb && TbankApi::isStatusRegression($storedStatus, $status)) {
                $this->respondPlain(200, 'OK');
                return;
            }
            // A delayed duplicate of the original hold/capture cannot resolve a later in-flight Cancel/Confirm.
            // A fresh GetState or a new operation status can resolve it.
            if ($storedStatus === $status && in_array($status, ['AUTHORIZED', 'CONFIRMED'], true)
                && !empty($tx['reconcile_required']) && empty($tx['order_sync_progress'])) {
                $this->respondPlain(200, 'OK');
                return;
            }
            if (TbankApi::unknownRefundBase($tx, $status)) {
                $this->model_extension_payment_tbank->updateTransaction($paymentId, ['reconcile_required' => 1]);
                $this->model_extension_payment_tbank->addLog('WARNING', 'REFUND_CAPTURE_UNKNOWN', ['status' => $status], $orderId, $paymentId);
                $this->respondPlain(503, 'CAPTURE_AMOUNT_UNKNOWN');
                return;
            }

            // 3. Verify exact payment Amount in kopeks against saved local attempt on authorization / confirmation events
            // Note: Two-stage holds (PayType=T) legitimately support partial Confirm (0 < Amount <= tx.amount)
            $txPayType = strtoupper((string)($tx['pay_type'] ?? 'O'));
            $amtCheck  = TbankApi::validateTransactionAmount($tx, $status, $webhookAmountKop);
            if (empty($amtCheck['ok'])) {
                $this->model_extension_payment_tbank->addLog('ERROR', 'WEBHOOK_AMOUNT_MISMATCH', [
                    'expected' => $txAmountKop,
                    'received' => $webhookAmountKop,
                    'reason'   => (string)($amtCheck['reason'] ?? 'amount_mismatch'),
                    'pay_type' => $txPayType,
                    'status'   => $status,
                    'payment'  => $paymentId,
                ], $orderId, $paymentId);
                $this->respondPlain(400, 'AMOUNT_MISMATCH');
                return;
            }

            // 4. Update transaction row with authoritative refund reconciliation (immune to webhook retries & double-counting)
            $prevStatus        = strtoupper((string)($tx['status'] ?? ''));
            $prevConfirmed     = (int)($tx['confirmed_amount'] ?? 0);
            $prevRefunded      = TbankApi::cancelledAmount($tx, $status);
            $prevSyncStatus    = strtoupper((string)($tx['order_sync_status'] ?? ''));
            $prevSyncConfirmed = (int)($tx['order_sync_confirmed'] ?? 0);
            $prevSyncRefunded  = (int)($tx['order_sync_refunded'] ?? 0);
            $prevReconcileReq  = !empty($tx['reconcile_required']) ? 1 : 0;
            $hasPendingPlan    = trim((string)($tx['order_sync_progress'] ?? '')) !== '';

            $rawWebhookStatus = $status;
            $holdOrderSync    = false;
            $conflictReason   = '';
            $nextConfirmed    = $prevConfirmed;
            $nextRefunded     = $prevRefunded;

            $updateFields = [
                'status'     => $status,
                'error_code' => (string)($payload['ErrorCode'] ?? '0'),
            ];
            if (!empty($payload['Pan'])) {
                $updateFields['pan'] = substr((string)$payload['Pan'], 0, 32);
            }
            if (!empty($payload['CardId'])) {
                $updateFields['card_id'] = substr((string)$payload['CardId'], 0, 64);
            }
            if (!empty($payload['RebillId'])) {
                $updateFields['rebill_id'] = substr((string)$payload['RebillId'], 0, 64);
            }

            if ($status === 'CONFIRMED') {
                $nextConfirmed = $amount;
                $updateFields += TbankApi::captureAccounting($tx, $nextConfirmed);
            } elseif (in_array($status, ['PARTIAL_REFUNDED', 'PARTIAL_REVERSED', 'REFUNDED', 'REVERSED'], true)) {
                if (in_array($status, ['PARTIAL_REFUNDED', 'REFUNDED'], true) && $prevConfirmed <= 0 && $txAmountKop > 0) {
                    $nextConfirmed = $txAmountKop;
                    $updateFields['confirmed_amount'] = $nextConfirmed;
                }
                $effectiveCap = (in_array($status, ['PARTIAL_REFUNDED', 'REFUNDED'], true) && $nextConfirmed > 0 && $nextConfirmed <= $txAmountKop)
                    ? $nextConfirmed
                    : $txAmountKop;

                $hasNewAmount   = isset($payload['NewAmount']) && is_numeric($payload['NewAmount']);
                $newAmountKop   = $hasNewAmount ? max(0, (int)$payload['NewAmount']) : null;
                $stateCheck     = null;
                $isPartialSuspicion = (
                    in_array($status, ['REFUNDED', 'REVERSED'], true)
                    && (
                        ($newAmountKop !== null && $newAmountKop > 0)
                        || ($amount > 0 && $amount < $effectiveCap)
                    )
                );

                if (in_array($status, ['PARTIAL_REFUNDED', 'PARTIAL_REVERSED'], true) && !$hasNewAmount) {
                    $stateCheck = $api->getState($paymentId);
                } elseif ($isPartialSuspicion) {
                    // Authoritative verification via GetState whenever REFUNDED/REVERSED contradicts NewAmount or partial operation Amount (e.g. SBP partial refund)
                    $stateCheck = $api->getState($paymentId);
                }

                $rec = TbankApi::reconcileRefundState(
                    $status,
                    $effectiveCap,
                    $prevRefunded,
                    $newAmountKop,
                    $amount > 0 ? $amount : null,
                    $stateCheck
                );

                $status         = (string)$rec['status'];
                $nextRefunded   = (int)$rec['refunded_amount'];
                $holdOrderSync  = !empty($rec['hold_order_sync']);
                $conflictReason = (string)($rec['reason'] ?? '');

                // Clear pending admin delta once we have an authoritative balance; preserve prevRefunded when unconfirmed
                if (!$holdOrderSync) {
                    $updateFields['admin_refunded_pending'] = 0;
                } else {
                    $updateFields['reconcile_required'] = 1;
                }

                $updateFields['status']          = $status;
                $updateFields[TbankApi::cancellationColumn($status)] = $nextRefunded;

                if (!empty($rec['conflict'])) {
                    $this->model_extension_payment_tbank->addLog('WARNING', 'WEBHOOK_REFUND_STATUS_CONFLICT', [
                        'payment_id'      => $paymentId,
                        'order_id'        => $orderId,
                        'bank_status'     => $rawWebhookStatus,
                        'bank_amount'     => $amount,
                        'bank_new_amount' => $newAmountKop,
                        'get_state'       => $stateCheck,
                        'reconciled_to'   => $status,
                        'refunded_amount' => $nextRefunded,
                        'remaining_kop'   => (int)$rec['remaining_amount'],
                        'hold_order_sync' => $holdOrderSync,
                        'reason'          => $conflictReason,
                    ], $orderId, $paymentId);
                }
            }

            // Monotonic state-machine guard: ignore out-of-order regressive webhooks (checked after refund normalization)
            if (!$txMissingInDb && $prevStatus !== '' && TbankApi::isStatusRegression($prevStatus, $status)) {
                $this->model_extension_payment_tbank->addLog('WARNING', 'WEBHOOK_REGRESSION_IGNORED', [
                    'payment_id'      => $paymentId,
                    'order_id'        => $orderId,
                    'current_status'  => $prevStatus,
                    'incoming_status' => $status,
                ], $orderId, $paymentId);
                $this->respondPlain(200, 'OK');
                return;
            }

            $this->model_extension_payment_tbank->updateTransaction($paymentId, $updateFields);

            // Save customer card token (RebillId) when Recurrent=Y was requested and payment succeeded
            $storeSavedCardsOn = $this->hasStoreSetting($webhookStoreId, 'payment_tbank_enable_saved_cards')
                ? (bool)$this->getStoreSettingValue($webhookStoreId, 'payment_tbank_enable_saved_cards', false)
                : false;
            if (
                in_array($status, ['AUTHORIZED', 'CONFIRMED'], true)
                && !empty($payload['RebillId'])
                && !empty($payload['Pan'])
                && $storeSavedCardsOn
            ) {
                $this->maybeSaveCustomerCard($orderId, $payload, $webhookStoreId);
            }

            // 5. Idempotency + crash-recovery checkpoint guard (critical on MyISAM where order writes are non-transactional):
            // Only skip OpenCart order update when BOTH transaction state AND order_sync_* checkpoint match AND no conflict reconcile is pending.
            $trackedOrderStatuses = [
                'AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'REFUNDED', 'REVERSED',
                'PARTIAL_REVERSED', 'REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED',
            ];
            $isTrackedOrderStatus = in_array($status, $trackedOrderStatuses, true);
            $amountsUnchanged     = ($nextConfirmed === $prevConfirmed && $nextRefunded === $prevRefunded);
            $orderSyncDone        = (
                !$txMissingInDb
                && $prevReconcileReq === 0
                && !$hasPendingPlan
                && !$holdOrderSync
                && $prevSyncStatus === $status
                && $prevSyncConfirmed === $nextConfirmed
                && $prevSyncRefunded === $nextRefunded
            );

            if (!$txMissingInDb && !$holdOrderSync && $prevStatus === $status && $amountsUnchanged && (!$isTrackedOrderStatus || $orderSyncDone)) {
                $this->respondPlain(200, 'OK');
                return;
            }

            // 6. Map T-Bank status to OpenCart order status & append history (or silent conflict review note)
            // If OpenCart order update fails (e.g. MyISAM lock/error), return HTTP 500 without marking order_sync_*
            // so T-Bank retries the webhook and finishes updating the order.
            if ($isTrackedOrderStatus) {
                $refundDeltaForNote = max(0, $nextRefunded - $prevRefunded);
                $displayAmountKop   = (in_array($status, ['PARTIAL_REFUNDED', 'PARTIAL_REVERSED'], true) && $refundDeltaForNote > 0)
                    ? $refundDeltaForNote
                    : $amount;
                $currSym = $this->resolveBankCurrencySymbol($tx ?? [], $webhookStoreId);
                try {
                    if ($holdOrderSync) {
                        // Record conflict note ONCE per PaymentId without changing order status and WITHOUT calling markOrderSyncCompleted()
                        // so subsequent confirmed partial/full refund or Cron GetState WILL update the order!
                        if (!$this->model_extension_payment_tbank->hasOrderHistoryWithMarker($orderId, $paymentId, 'требуется сверка возврата')) {
                            $this->load->model('checkout/order');
                            $orderRow = $this->model_checkout_order->getOrder($orderId);
                            $curOcId  = (int)($orderRow['order_status_id'] ?? 0);
                            if ($curOcId > 0) {
                                $conflictComment = sprintf(
                                    'Т-Банк Webhook (требуется сверка возврата · PaymentId: %s): %s',
                                    $paymentId,
                                    $conflictReason !== '' ? $conflictReason : ('противоречивый статус ' . $rawWebhookStatus)
                                );
                                $this->model_extension_payment_tbank->addSilentOrderHistory($orderId, $curOcId, $conflictComment);
                            }
                        }
                    } else {
                        $comment = sprintf(
                            'Т-Банк Webhook: статус %s · PaymentId: %s · Сумма: %.2f %s%s',
                            $status,
                            $paymentId,
                            $displayAmountKop / 100,
                            $currSym,
                            !empty($payload['Pan']) ? ' · Карта: ' . $payload['Pan'] : ''
                        );
                        $this->syncOpenCartOrderStatusWithPlan($tx, $orderId, $status, $comment, $displayAmountKop, $paymentId, $nextConfirmed, $nextRefunded);
                        $this->model_extension_payment_tbank->markOrderSyncCompleted($paymentId, $status, $nextConfirmed, $nextRefunded);
                    }
                } catch (\Throwable $syncErr) {
                    $this->model_extension_payment_tbank->addLog('ERROR', 'WEBHOOK_ORDER_SYNC_FAILED', [
                        'payment_id' => $paymentId,
                        'order_id'   => $orderId,
                        'status'     => $status,
                        'error'      => $syncErr->getMessage(),
                    ], $orderId, $paymentId);
                    $this->respondPlain(500, 'ORDER_SYNC_FAILED');
                    return;
                }
            }

            // Strict plain-text OK response required by T-Bank API v2
            $this->respondPlain(200, 'OK');
            $this->scheduleSilentCertMaintenance();
        } finally {
            $this->model_extension_payment_tbank->releaseAdvisoryLock($lockKey);
        }
    }

    private function handleFiscalNotification(array $payload, string $paymentId, ?array $tx): void
    {
        $model = $this->model_extension_payment_tbank;
        if (!$tx || ($tx['amount_mode'] ?? '') === 'unverified_webhook' || (int)$tx['amount'] <= 0) {
            // Init may still be saving the payment. The bank retries unacknowledged notifications.
            $model->addLog('WARNING', 'WEBHOOK_RECEIPT_AWAITING_PAYMENT', [], null, $paymentId);
            $this->respondPlain(503, 'PAYMENT_NOT_READY');
            return;
        }

        $orderId = (int)$tx['order_id'];
        if ($orderId <= 0 || (string)$tx['payment_id'] !== $paymentId
            || (string)$tx['terminal_key'] !== $payload['TerminalKey']
            || (array_key_exists('OrderId', $payload)
                && ((string)$payload['OrderId'] === '' || (string)$payload['OrderId'] !== (string)$tx['tbank_order_id']))) {
            $model->addLog('ERROR', 'WEBHOOK_RECEIPT_IDENTITY_MISMATCH', [], null, $paymentId);
            $this->respondPlain(403, 'RECEIPT_IDENTITY_MISMATCH');
            return;
        }

        // Only root scalars participate in the bank signature. Receipt contains customer data
        // and covers multiple kinds of fiscal documents for the same payment.
        $details = TbankApi::fiscalNotificationLogContext($payload);
        require_once DIR_SYSTEM . 'library/tbank/TbankClosingReceipt.php';
        require_once DIR_SYSTEM . 'library/tbank/TbankFiscalDocuments.php';
        \TbankFiscalDocuments::receive($this->db, $tx, $payload);
        \TbankClosingReceipt::recordEvidence($this->db, $tx, $details);
        $ok = ($details['Success'] ?? false) && ($details['ErrorCode'] ?? '') === '0';
        $model->addLog($ok ? 'INFO' : 'WARNING', 'WEBHOOK_RECEIPT', $details, $orderId, $paymentId);
        $this->respondPlain(200, 'OK');
    }

    /**
     * AJAX polling endpoint for inline SBP QR payment modal.
     * Enforces session order ownership so callers cannot probe arbitrary PaymentIds.
     */
    public function checkStatus(): void
    {
        $paymentId       = trim((string)($this->request->get['payment_id'] ?? ''));
        $sessionOrderId  = (int)($this->session->data['order_id'] ?? 0);
        $repayOrderId    = $this->repayContextOrder();
        $scope = !empty($this->request->get['repay']) || isset($this->request->get['order_id'])
            ? [$repayOrderId] : [$sessionOrderId, $repayOrderId];
        $allowedOrderIds = array_values(array_unique(array_filter($scope, static function ($id) {
            return $id > 0;
        })));

        if (empty($allowedOrderIds) || !preg_match('/^[0-9]{1,32}$/', $paymentId)) {
            $this->sendJson(['status' => 'UNKNOWN', 'paid' => false]);
            return;
        }

        $this->load->model('extension/payment/tbank');
        $tx = $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId);
        if (!$tx || !in_array((int)$tx['order_id'], $allowedOrderIds, true)) {
            $this->sendJson(['status' => 'NOT_FOUND', 'paid' => false]);
            return;
        }

        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        $checkUnavailable = false;
        if (TbankApi::isSavedCardChargePending($tx) || in_array($tx['status'], ['NEW', 'FORM_SHOWED', 'AUTHORIZING', 'CONFIRMING', '3DS_CHECKING', '3DS_CHECKED'], true)) {
            $this->load->model('checkout/order');
            $orderRow     = $this->model_checkout_order->getOrder((int)$tx['order_id']);
            $orderStoreId = (int)($orderRow['store_id'] ?? $this->config->get('config_store_id'));
            $state = $this->getStateForPayment($orderStoreId, $tx, $paymentId);
            $checkUnavailable = empty($state['Success']) || empty($state['Status']);
            if (!$checkUnavailable) {
                $newStatus = strtoupper(trim((string)$state['Status']));
                if ($newStatus !== strtoupper((string)$tx['status']) && !TbankApi::isStatusRegression((string)$tx['status'], $newStatus)) {
                    $this->applyGatewayStatusUpdate(
                        $tx,
                        $newStatus,
                        TbankApi::extractGatewayAmountKop($state),
                        'Т-Банк СБП QR (GetState)'
                    );
                    // ALWAYS build shopper response from the persisted DB row after validation (never trust unverified in-memory $newStatus!)
                    $freshTx = $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId);
                    if ($freshTx) {
                        $tx = $freshTx;
                    }
                }
            }
        }

        $dbStatus          = strtoupper(trim((string)($tx['status'] ?? '')));
        $reconcileRequired = !empty($tx['reconcile_required']) || TbankApi::isSavedCardChargePending($tx);
        $isPaid            = !$reconcileRequired && in_array($dbStatus, ['AUTHORIZED', 'CONFIRMED'], true);
        $isFailed          = in_array($dbStatus, ['REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED'], true);
        $isRepayTx         = ($repayOrderId > 0 && (int)$tx['order_id'] === $repayOrderId && (!empty($this->request->get['repay']) || $repayOrderId !== $sessionOrderId));
        $this->sendJson([
            'status'             => $dbStatus,
            'paid'               => $isPaid,
            'failed'             => $isFailed,
            'check_unavailable'  => $checkUnavailable,
            'reconcile_required' => $reconcileRequired,
            'redirectUrl'        => $isPaid ? str_replace('&amp;', '&', $this->url->link('extension/payment/tbank/success', $isRepayTx ? self::repayReturnQuery($repayOrderId) : '', true)) : '',
        ]);
    }

    /**
     * Customer Return URL (SuccessURL) with fallback GetState check.
     * Isolates /repay return flow from active checkout session so the shopper's current cart is never wiped.
     */
    public function success(): void
    {
        $isRepay = !empty($this->request->get['repay'])
            || (empty($this->session->data['order_id']) && !empty($this->session->data['tbank_repay_order_id']));
        $orderId = $isRepay
            ? $this->repayContextOrder()
            : (int)($this->session->data['order_id'] ?? 0);
        if ($orderId <= 0 && !$isRepay) {
            // Preserve confirmed order reference on browser F5 refresh of custom SuccessURL page
            $orderId = (int)($this->session->data['tbank_last_success_order_id'] ?? 0);
        }

        if ($orderId <= 0) {
            // Never redirect to checkout/success or clear cart without an identified confirmed transaction
            $this->renderPayStatusPage(
                'Оплата не подтверждена',
                'Не удалось определить заказ для проверки оплаты. Корзина не изменялась — проверьте статус заказа в личном кабинете или повторите оплату.'
            );
            return;
        }

        $this->load->model('checkout/order');
        $this->load->model('extension/payment/tbank');
        $orderInfo    = $this->model_checkout_order->getOrder($orderId) ?: null;
        $orderStoreId = (int)($orderInfo['store_id'] ?? $this->config->get('config_store_id'));
        $latestTx     = $this->model_extension_payment_tbank->getPrimaryTransactionByOrderId($orderId);

        if (!$orderInfo || !$latestTx) {
            // Missing transaction: never wipe cart or display fake success
            $this->renderPayStatusPage(
                'Оплата не подтверждена',
                'Платёж по заказу #' . $orderId . ' не найден или ещё не подтверждён банком. Корзина сохранена — проверьте заказ в личном кабинете или повторите оплату.'
            );
            return;
        }

        if (in_array(strtoupper((string)$latestTx['status']), ['NEW', 'FORM_SHOWED', 'AUTHORIZING', 'CONFIRMING', '3DS_CHECKING', '3DS_CHECKED', 'REVERSING', 'REFUNDING'], true)) {
            $state = $this->getStateForPayment($orderStoreId, $latestTx, (string)$latestTx['payment_id']);
            $stStr = !empty($state['Success']) ? strtoupper(trim((string)($state['Status'] ?? ''))) : '';
            if (in_array($stStr, ['AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED', 'REFUNDED', 'REVERSED', 'REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED'], true)) {
                $this->applyGatewayStatusUpdate(
                    $latestTx,
                    $stStr,
                    TbankApi::extractGatewayAmountKop($state),
                    'Т-Банк (GetState при возврате клиента)'
                );
                $orderInfo = $this->model_checkout_order->getOrder($orderId) ?: $orderInfo;
                $latestTx  = $this->model_extension_payment_tbank->getPrimaryTransactionByOrderId($orderId) ?: $latestTx;
            }
        }

        $finalTxStatus = strtoupper((string)($latestTx['status'] ?? ''));

        // Failed/expired payment: keep tbank_repay_order_id intact so /fail?repay=1 knows the order for retry
        if (in_array($finalTxStatus, ['REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED'], true)) {
            $failQuery = $isRepay ? self::repayReturnQuery($orderId) : '';
            $this->response->redirect(str_replace('&amp;', '&', $this->url->link('extension/payment/tbank/fail', $failQuery, true)));
            return;
        }

        // Fully refunded / reversed payment must never render success or clear cart
        if (in_array($finalTxStatus, ['REFUNDED', 'REVERSED'], true)) {
            $this->renderPayStatusPage(
                'Оплата по заказу #' . $orderId . ' возвращена',
                'Платёж по заказу #' . $orderId . ' был полностью возвращён или отменён. Если это произошло по ошибке, повторите оплату или свяжитесь с магазином.'
            );
            return;
        }

        // Pending / unconfirmed / held-for-reconciliation payment: keep tbank_repay_order_id and cart intact until actually confirmed
        if (!empty($latestTx['reconcile_required']) || !in_array($finalTxStatus, ['AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED'], true)) {
            $this->renderPayStatusPage(
                'Ожидание подтверждения оплаты',
                'Банк ещё обрабатывает платёж по заказу #' . $orderId . '. Обновите страницу через несколько секунд или проверьте статус заказа в личном кабинете.'
            );
            return;
        }

        if (!$isRepay) {
            $this->session->data['tbank_last_success_order_id'] = $orderId;
        }

        $customTpl = trim((string)($this->hasStoreSetting($orderStoreId, 'payment_tbank_success_text')
            ? $this->getStoreSettingValue($orderStoreId, 'payment_tbank_success_text', '')
            : ''));
        if ($customTpl !== '' && $orderInfo) {
            if (!$isRepay) {
                $this->clearCheckoutSessionAfterSuccess();
            }
            $this->renderCustomOutcomePage('Оплата успешно выполнена', $customTpl, $orderInfo, $latestTx, true);
            return;
        }

        if ($isRepay) {
            if ($this->customer->isLogged() && $orderId > 0) {
                $this->response->redirect(str_replace('&amp;', '&', $this->url->link('account/order/info', 'order_id=' . $orderId, true)));
                return;
            }
            $this->renderPayStatusPage(
                'Оплата заказа #' . $orderId . ' выполнена',
                'Спасибо! Оплата успешно принята. Информация о статусе заказа обновлена.'
            );
            return;
        }

        $this->response->redirect(str_replace('&amp;', '&', $this->url->link('checkout/success', '', true)));
    }

    public function fail(): void
    {
        $this->load->language('extension/payment/tbank');
        $isRepay   = !empty($this->request->get['repay'])
            || (empty($this->session->data['order_id']) && !empty($this->session->data['tbank_repay_order_id']));
        $orderId   = $isRepay
            ? $this->repayContextOrder()
            : (int)($this->session->data['order_id'] ?? 0);

        $orderInfo    = null;
        $orderStoreId = (int)$this->config->get('config_store_id');
        if ($orderId > 0) {
            $this->load->model('checkout/order');
            $this->load->model('extension/payment/tbank');
            $orderInfo    = $this->model_checkout_order->getOrder($orderId) ?: null;
            $orderStoreId = (int)($orderInfo['store_id'] ?? $orderStoreId);
            $latestTx     = $this->model_extension_payment_tbank->getPrimaryTransactionByOrderId($orderId);
            $customTpl    = trim((string)($this->hasStoreSetting($orderStoreId, 'payment_tbank_fail_text')
                ? $this->getStoreSettingValue($orderStoreId, 'payment_tbank_fail_text', '')
                : ''));
            if ($customTpl !== '' && $orderInfo) {
                $this->renderCustomOutcomePage('Оплата не завершена', $customTpl, $orderInfo, $latestTx, false);
                return;
            }
        }

        if ($isRepay) {
            $repayUrl = $orderInfo ? $this->buildSignedPayUrl($orderInfo, (int)($orderInfo['store_id'] ?? 0)) : '';
            if ($repayUrl !== '') {
                $this->response->redirect($repayUrl);
            } else {
                $this->renderPayStatusPage('Оплата не завершена', 'Откройте платёжную ссылку из заказа и повторите попытку.');
            }
            return;
        }

        $this->session->data['error'] = $this->language->get('text_payment_failed');
        $this->response->redirect(str_replace('&amp;', '&', $this->url->link('checkout/checkout', '', true)));
    }

    /**
     * Minimal clean return endpoint used inside Embedded iFrame mode so window.top navigates cleanly
     * without rendering full header/footer inside the narrow checkout iframe.
     */
    public function iframeReturn(): void
    {
        $status  = strtolower(trim((string)($this->request->get['status'] ?? 'success')));
        $isRepay = !empty($this->request->get['repay'])
            || (empty($this->session->data['order_id']) && !empty($this->session->data['tbank_repay_order_id']));
        $orderId = $isRepay
            ? $this->repayContextOrder()
            : (int)($this->session->data['order_id'] ?? 0);

        $repayQuery = $isRepay ? self::repayReturnQuery($orderId) : '';
        if ($status === 'success') {
            if ($orderId > 0) {
                $this->load->model('checkout/order');
                $this->load->model('extension/payment/tbank');
                $orderInfo = $this->model_checkout_order->getOrder($orderId) ?: null;
                $tx = $this->model_extension_payment_tbank->getPrimaryTransactionByOrderId($orderId);
                if ($tx && in_array($tx['status'], ['NEW', 'FORM_SHOWED', 'AUTHORIZING', 'CONFIRMING', '3DS_CHECKING', '3DS_CHECKED'], true)) {
                    $orderStoreId = (int)($orderInfo['store_id'] ?? $this->config->get('config_store_id'));
                    $state = $this->getStateForPayment($orderStoreId, $tx, (string)$tx['payment_id']);
                    if (!empty($state['Success']) && in_array($state['Status'] ?? '', ['AUTHORIZED', 'CONFIRMED'], true)) {
                        $this->applyGatewayStatusUpdate(
                            $tx,
                            (string)$state['Status'],
                            TbankApi::extractGatewayAmountKop($state),
                            'Т-Банк iFrame (GetState при возврате)'
                        );
                    }
                }
            }
            $targetUrl = str_replace('&amp;', '&', $this->url->link('extension/payment/tbank/success', $repayQuery, true));
            $headline  = 'Возвращаемся в магазин для проверки оплаты…';
        } else {
            $targetUrl = str_replace('&amp;', '&', $this->url->link('extension/payment/tbank/fail', $repayQuery, true));
            $headline  = 'Оплата не завершена, возврат к оформлению...';
        }

        $safeHref = htmlspecialchars($targetUrl, ENT_QUOTES, 'UTF-8');
        $jsUrl    = json_encode($targetUrl, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $html = '<!doctype html><html lang="ru"><head><meta charset="utf-8"/>'
            . '<meta name="viewport" content="width=device-width,initial-scale=1"/>'
            . '<title>' . htmlspecialchars($headline, ENT_QUOTES, 'UTF-8') . '</title>'
            . '<style>body{margin:0;background:#fff;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#111317;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:24px;text-align:center;}'
            . 'a{display:inline-block;margin-top:12px;background:#FFDD2D;color:#111317;text-decoration:none;font-weight:600;padding:10px 18px;border-radius:8px;font-size:14px;}</style>'
            . '</head><body><div>'
            . '<div style="font-size:16px;font-weight:600;">' . htmlspecialchars($headline, ENT_QUOTES, 'UTF-8') . '</div>'
            . '<a href="' . $safeHref . '" target="_top">Продолжить</a>'
            . '</div><script>try{if(window.top&&window.top!==window.self){window.top.location.href=' . $jsUrl . ';}else{window.location.href=' . $jsUrl . ';}}catch(e){window.location.href=' . $jsUrl . ';}</script></body></html>';

        $this->response->addHeader('Content-Type: text/html; charset=utf-8');
        $this->response->setOutput($html);
    }

    /**
     * Token-protected Cron endpoint to reconcile stale NEW/AUTHORIZED transactions via GetState.
     */
    public function cronSync(): void
    {
        $expectedKey = trim((string)$this->config->get('payment_tbank_cron_token'));
        $givenKey    = trim((string)($this->request->get['key'] ?? ''));

        if ($expectedKey === '' || strlen($expectedKey) < 16 || !hash_equals($expectedKey, $givenKey)) {
            $this->respondPlain(403, 'FORBIDDEN');
            return;
        }

        $this->load->model('extension/payment/tbank');
        $this->load->model('checkout/order');
        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        // Self-heal DB schema before Cron runs so upgrading files before opening admin/checkout never fails with missing columns
        $this->model_extension_payment_tbank->ensureClosingReceiptColumn();

        $activeStoreId = (int)$this->config->get('config_store_id');
        $cronLockKey   = 'tbank_cron_sync_' . $activeStoreId;
        if (!$this->model_extension_payment_tbank->acquireAdvisoryLock($cronLockKey, 0)) {
            $this->sendJson(['ok' => true, 'skipped' => 'locked', 'store_id' => $activeStoreId]);
            return;
        }

        try {
            $linkTtlMin   = max(1440, min(43200, (int)($this->config->get('payment_tbank_link_ttl') ?: 60)));
            $lookbackDays = max(7, min(60, (int)ceil($linkTtlMin / 1440) + 1));

            foreach ($this->operations()->dueClosings($activeStoreId) as $job) {
                $this->workClosingJob($job);
            }
            foreach ($this->operations()->dueInits($activeStoreId) as $intent) {
                $intentOrderId = (int)$intent['order_id'];
                $key = 'tbank_pay_' . $intentOrderId;
                if ($this->model_extension_payment_tbank->acquireAdvisoryLock($key, 0)) {
                    try {
                        $this->reconcileCheckoutIntent($intentOrderId, $activeStoreId);
                    } finally {
                        $this->model_extension_payment_tbank->releaseAdvisoryLock($key);
                    }
                }
            }

            $pending = $this->model_extension_payment_tbank->getPendingTransactions(30, $lookbackDays, '', $activeStoreId);
            $synced  = 0;

            foreach ($pending as $tx) {
                $pid       = (string)$tx['payment_id'];
                $oldStatus = strtoupper((string)$tx['status']);
                $state     = $this->getStateForPayment($activeStoreId, $tx, $pid);
                if (empty($state['Success']) || empty($state['Status'])) {
                    if (!empty($tx['reconcile_required'])) {
                        $this->model_extension_payment_tbank->recordReconcileBackoff($pid, (int)($tx['reconcile_attempts'] ?? 0));
                    } else {
                        $this->model_extension_payment_tbank->touchTransactionModified($pid);
                    }
                    continue;
                }
                $newStatus = strtoupper(trim((string)$state['Status']));
                if (TbankApi::isStatusRegression($oldStatus, $newStatus)) {
                    $this->model_extension_payment_tbank->addLog('WARNING', 'CRON_REGRESSION_IGNORED', [
                        'payment_id'      => $pid,
                        'current_status'  => $oldStatus,
                        'incoming_status' => $newStatus,
                    ], (int)$tx['order_id'], $pid);
                    if (!empty($tx['reconcile_required'])) {
                        $this->model_extension_payment_tbank->recordReconcileBackoff($pid, (int)($tx['reconcile_attempts'] ?? 0));
                    } else {
                        $this->model_extension_payment_tbank->touchTransactionModified($pid);
                    }
                    continue;
                }
                $stateAmount    = TbankApi::extractGatewayAmountKop($state);
                $isPartialSame  = ($newStatus === $oldStatus && in_array($newStatus, ['PARTIAL_REFUNDED', 'PARTIAL_REVERSED'], true));
                $hasPendingPlan = trim((string)($tx['order_sync_progress'] ?? '')) !== '';
                $needsOrderSync = (
                    !empty($tx['reconcile_required'])
                    || $hasPendingPlan
                    || strtoupper((string)($tx['order_sync_status'] ?? '')) !== $newStatus
                    || (int)($tx['order_sync_confirmed'] ?? 0) !== (int)($tx['confirmed_amount'] ?? 0)
                    || (int)($tx['order_sync_refunded'] ?? 0) !== TbankApi::cancelledAmount($tx, $newStatus)
                );
                if ($newStatus !== $oldStatus || $isPartialSame || $needsOrderSync) {
                    $this->applyGatewayStatusUpdate(
                        $tx,
                        $newStatus,
                        $stateAmount,
                        'Т-Банк Cron (GetState)',
                        true
                    );
                    if ($newStatus !== $oldStatus || $needsOrderSync) {
                        $synced++;
                    }
                } else {
                    $this->model_extension_payment_tbank->touchTransactionModified($pid);
                }
            }

            $this->model_extension_payment_tbank->pruneOldLogs();
            $this->scheduleSilentCertMaintenance();
            $this->sendJson(['ok' => true, 'store_id' => $activeStoreId, 'checked' => count($pending), 'updated' => $synced]);
        } finally {
            $this->model_extension_payment_tbank->releaseAdvisoryLock($cronLockKey);
        }
    }

    /**
     * Atomically updates transaction status + confirmed_amount and appends OpenCart order history
     * under per-PaymentId MySQL advisory lock so SBP QR polling, SuccessURL, Cron, and Webhook
     * never race or send duplicate customer e-mails.
     */
    private function applyGatewayStatusUpdate(array $tx, string $newStatus, ?int $amountKop, string $sourceLabel, bool $isFromCron = false): void
    {
        $paymentId = (string)($tx['payment_id'] ?? '');
        $orderId   = (int)($tx['order_id'] ?? 0);
        $newStatus = strtoupper(trim($newStatus));
        if ($paymentId === '' || $orderId <= 0 || $newStatus === '') {
            return;
        }
        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';

        $lockKey = 'tbank_wh_' . substr($paymentId, 0, 32);
        $locked  = $this->model_extension_payment_tbank->acquireAdvisoryLock($lockKey, 5);
        if (!$locked) {
            $this->model_extension_payment_tbank->addLog('WARNING', 'STATUS_UPDATE_LOCK_BUSY', [
                'payment_id' => $paymentId,
                'status'     => $newStatus,
                'source'     => $sourceLabel,
            ], $orderId, $paymentId);
            return;
        }
        try {
            // Re-read authoritative row under lock so a simultaneous webhook wins cleanly without duplicate history
            $freshTx = $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId);
            if ($freshTx) {
                $tx = $freshTx;
                $orderId = (int)($tx['order_id'] ?? $orderId);
            }

            $prevStatus = strtoupper((string)($tx['status'] ?? ''));
            if ($prevStatus !== '' && TbankApi::isStatusRegression($prevStatus, $newStatus)) {
                $this->model_extension_payment_tbank->addLog('WARNING', 'STATE_REGRESSION_IGNORED', [
                    'payment_id'      => $paymentId,
                    'order_id'        => $orderId,
                    'current_status'  => $prevStatus,
                    'incoming_status' => $newStatus,
                    'source'          => $sourceLabel,
                ], $orderId, $paymentId);
                return;
            }

            $txAmount          = (int)($tx['amount'] ?? 0);
            $txPayType         = strtoupper((string)($tx['pay_type'] ?? 'O'));
            $txAmountMode      = strtolower(trim((string)($tx['amount_mode'] ?? 'full')));
            $confirmedPrev     = (int)($tx['confirmed_amount'] ?? 0);
            $refundedPrev      = TbankApi::cancelledAmount($tx, $newStatus);
            $prevSyncStatus    = strtoupper((string)($tx['order_sync_status'] ?? ''));
            $prevSyncConfirmed = (int)($tx['order_sync_confirmed'] ?? 0);
            $prevSyncRefunded  = (int)($tx['order_sync_refunded'] ?? 0);
            $prevReconcileReq  = !empty($tx['reconcile_required']) ? 1 : 0;
            $hasPendingPlan    = trim((string)($tx['order_sync_progress'] ?? '')) !== '';

            // Never auto-confirm quarantined unverified webhook records without a saved Init attempt
            if ($txAmountMode === 'unverified_webhook' || $txAmount <= 0) {
                $this->model_extension_payment_tbank->updateTransaction($paymentId, ['reconcile_required' => 1]);
                if ($isFromCron) {
                    $this->model_extension_payment_tbank->recordReconcileBackoff($paymentId, (int)($tx['reconcile_attempts'] ?? 0));
                }
                $this->model_extension_payment_tbank->addLog('WARNING', 'GATEWAY_UNVERIFIED_TX_HELD', [
                    'payment_id'  => $paymentId,
                    'order_id'    => $orderId,
                    'bank_status' => $newStatus,
                    'bank_amount' => $amountKop,
                    'amount_mode' => $txAmountMode,
                    'source'      => $sourceLabel,
                ], $orderId, $paymentId);
                return;
            }

            if (TbankApi::unknownRefundBase($tx, $newStatus)) {
                $this->model_extension_payment_tbank->updateTransaction($paymentId, ['reconcile_required' => 1]);
                if ($isFromCron) {
                    $this->model_extension_payment_tbank->recordReconcileBackoff($paymentId, (int)($tx['reconcile_attempts'] ?? 0));
                }
                $this->model_extension_payment_tbank->addLog('WARNING', 'REFUND_CAPTURE_UNKNOWN', ['status' => $newStatus], $orderId, $paymentId);
                return;
            }

            // Strictly require bank-confirmed positive Amount on AUTHORIZED / CONFIRMED (NEVER substitute local $txAmount!)
            $amtCheck = TbankApi::validateTransactionAmount($tx, $newStatus, $amountKop);
            if (empty($amtCheck['ok'])) {
                $this->model_extension_payment_tbank->updateTransaction($paymentId, ['reconcile_required' => 1]);
                if ($isFromCron) {
                    $this->model_extension_payment_tbank->recordReconcileBackoff($paymentId, (int)($tx['reconcile_attempts'] ?? 0));
                }
                $logCode = (($amtCheck['code'] ?? '') === 'mismatch') ? 'GATEWAY_AMOUNT_MISMATCH' : 'GATEWAY_AMOUNT_MISSING';
                $this->model_extension_payment_tbank->addLog('ERROR', $logCode, [
                    'payment_id' => $paymentId,
                    'order_id'   => $orderId,
                    'expected'   => $txAmount,
                    'received'   => $amountKop,
                    'reason'     => (string)($amtCheck['reason'] ?? 'invalid_amount'),
                    'pay_type'   => $txPayType,
                    'status'     => $newStatus,
                    'source'     => $sourceLabel,
                ], $orderId, $paymentId);
                return;
            }

            $nextConfirmed  = $confirmedPrev;
            $nextRefunded   = $refundedPrev;
            $holdOrderSync  = false;
            $conflictReason = '';
            $rawIncoming    = $newStatus;
            $updateFields   = ['status' => $newStatus];

            if ($newStatus === 'CONFIRMED') {
                // $amountKop is already strictly validated (> 0 and matched) by validateConfirmedGatewayAmount()
                $nextConfirmed = (int)$amountKop;
                $updateFields += TbankApi::captureAccounting($tx, $nextConfirmed);
            } elseif (in_array($newStatus, ['REFUNDED', 'REVERSED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED'], true)) {
                $updateFields['admin_refunded_pending'] = 0;
                if (in_array($newStatus, ['PARTIAL_REFUNDED', 'REFUNDED'], true) && $confirmedPrev <= 0 && $txAmount > 0) {
                    $nextConfirmed = $txAmount;
                    $updateFields['confirmed_amount'] = $nextConfirmed;
                }
                $recBase = in_array($newStatus, ['REVERSED', 'PARTIAL_REVERSED'], true)
                    ? $txAmount
                    : (($nextConfirmed > 0 && $nextConfirmed <= $txAmount) ? $nextConfirmed : $txAmount);
                $stateStub = ['Success' => true, 'Status' => $newStatus];
                if ($amountKop !== null) {
                    $stateStub['Amount'] = $amountKop;
                }
                $rec = TbankApi::reconcileRefundState($newStatus, $recBase, $refundedPrev, null, null, $stateStub);
                $newStatus      = (string)$rec['status'];
                $nextRefunded   = (int)$rec['refunded_amount'];
                $holdOrderSync  = !empty($rec['hold_order_sync']);
                $conflictReason = (string)($rec['reason'] ?? '');
                $updateFields['status']          = $newStatus;
                $updateFields[TbankApi::cancellationColumn($newStatus)] = $nextRefunded;
                if ($holdOrderSync) {
                    $updateFields['reconcile_required'] = 1;
                }

                if (!empty($rec['conflict'])) {
                    $this->model_extension_payment_tbank->addLog('WARNING', 'GATEWAY_REFUND_STATUS_CONFLICT', [
                        'payment_id'      => $paymentId,
                        'order_id'        => $orderId,
                        'bank_status'     => $rawIncoming,
                        'bank_amount'     => $amountKop,
                        'reconciled_to'   => $newStatus,
                        'refunded_amount' => $nextRefunded,
                        'source'          => $sourceLabel,
                        'reason'          => $conflictReason,
                    ], $orderId, $paymentId);
                }
            }

            if ($prevStatus !== '' && TbankApi::isStatusRegression($prevStatus, $newStatus)) {
                return;
            }

            $orderSyncDone = (
                $prevReconcileReq === 0
                && !$hasPendingPlan
                && !$holdOrderSync
                && $prevSyncStatus === $newStatus
                && $prevSyncConfirmed === $nextConfirmed
                && $prevSyncRefunded === $nextRefunded
            );
            if (!$holdOrderSync && $prevStatus === $newStatus && $nextConfirmed === $confirmedPrev && $nextRefunded === $refundedPrev && $orderSyncDone) {
                return;
            }

            $this->model_extension_payment_tbank->updateTransaction($paymentId, $updateFields);

            $effectiveAmountKop = ($amountKop !== null && $amountKop > 0) ? $amountKop : (int)$tx['amount'];
            $this->load->model('checkout/order');
            $orderRowForSym = $this->model_checkout_order->getOrder($orderId);
            $symStoreId     = (int)($orderRowForSym['store_id'] ?? $this->config->get('config_store_id'));
            $currSym        = $this->resolveBankCurrencySymbol($tx, $symStoreId);
            try {
                if ($holdOrderSync) {
                    if ($isFromCron) {
                        $this->model_extension_payment_tbank->recordReconcileBackoff($paymentId, (int)($tx['reconcile_attempts'] ?? 0));
                    }
                    // Never mark order_sync_* completed on held conflict; deduplicate review note
                    if (!$this->model_extension_payment_tbank->hasOrderHistoryWithMarker($orderId, $paymentId, 'требуется сверка возврата')) {
                        $curOcId = (int)($orderRowForSym['order_status_id'] ?? 0);
                        if ($curOcId > 0) {
                            $this->model_extension_payment_tbank->addSilentOrderHistory(
                                $orderId,
                                $curOcId,
                                sprintf('%s (требуется сверка возврата · PaymentId: %s): %s', $sourceLabel, $paymentId, $conflictReason)
                            );
                        }
                    }
                } else {
                    $comment = sprintf(
                        '%s: статус %s · PaymentId: %s · Сумма: %.2f %s',
                        $sourceLabel,
                        $newStatus,
                        $paymentId,
                        $effectiveAmountKop / 100,
                        $currSym
                    );
                    $this->syncOpenCartOrderStatusWithPlan($tx, $orderId, $newStatus, $comment, $effectiveAmountKop, $paymentId, $nextConfirmed, $nextRefunded);
                    $this->model_extension_payment_tbank->markOrderSyncCompleted($paymentId, $newStatus, $nextConfirmed, $nextRefunded);
                }
            } catch (\Throwable $syncErr) {
                $this->model_extension_payment_tbank->addLog('ERROR', 'GATEWAY_ORDER_SYNC_FAILED', [
                    'payment_id' => $paymentId,
                    'order_id'   => $orderId,
                    'status'     => $newStatus,
                    'source'     => $sourceLabel,
                    'error'      => $syncErr->getMessage(),
                ], $orderId, $paymentId);
            }
        } finally {
            if ($locked) {
                $this->model_extension_payment_tbank->releaseAdvisoryLock($lockKey);
            }
        }
    }

    /**
     * Applies OpenCart order status transition with support for:
     * - status_id = 0 ("Do not change order status — record silent history note only")
     * - stale failed-attempt protection (never overwrite an already-paid order with a late REJECTED/EXPIRED attempt)
     * - granular customer e-mail notification toggles (notify) for AUTHORIZED and CONFIRMED
     * - polite customer-facing message in emails while preserving technical PaymentId audit silently for managers.
     */
    /**
     * Coordinates native OpenCart order synchronization and crash recovery across Webhook, HTTP cronSync,
     * 1-Click Charge, and interrupted CLI cron_sync.php runs.
     *
     * - Normal healthy path (no interrupted order_sync_progress):
     *   Captures a lightweight pre-transition stock snapshot (TbankApi::buildNativeTransitionSnapshot) and invokes
     *   OpenCart's native ModelCheckoutOrder::addOrderHistory() directly while oc_order.order_status_id is still at
     *   its previous value. This guarantees 100% native OpenCart handling of coupons (confirm/unconfirm), gift vouchers,
     *   reward points, affiliate commissions, customer e-mails, and all third-party oc_event hooks!
     * - Crash recovery path (order_sync_progress is non-empty from either a mid-addOrderHistory crash or an interrupted
     *   CLI cron_sync.php run): delegates to TbankApi::executeOrderSyncPlan() to finish ONLY the remaining undeducted
     *   products/options (with InnoDB transactions or MyISAM pre-mutation Write-Ahead Intent), never double-deducting.
     */
    private function syncOpenCartOrderStatusWithPlan(
        array $tx,
        int $orderId,
        string $tbankStatus,
        string $comment,
        int $amountKop,
        string $paymentId,
        int $nextConfirmed,
        int $nextRefunded
    ): void {
        $tbankStatus = strtoupper($tbankStatus);
        $trackedStatuses = [
            'AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'REFUNDED', 'REVERSED',
            'PARTIAL_REVERSED', 'REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED',
        ];
        if (!in_array($tbankStatus, $trackedStatuses, true)) {
            return;
        }

        $this->load->model('checkout/order');
        $this->load->model('extension/payment/tbank');

        $failStatuses = ['REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED'];
        if (in_array($tbankStatus, $failStatuses, true) && $this->model_extension_payment_tbank->hasPaidTransaction($orderId, $paymentId)) {
            $this->model_extension_payment_tbank->addLog('INFO', 'SKIP_STALE_FAIL_OVERWRITE', [
                'order_id'   => $orderId,
                'payment_id' => $paymentId,
                'status'     => $tbankStatus,
            ], $orderId, $paymentId !== '' ? $paymentId : null);
            return;
        }

        $orderInfo        = $this->model_checkout_order->getOrder($orderId);
        $orderStoreId     = (int)($orderInfo['store_id'] ?? $this->config->get('config_store_id'));
        $currentOcStatus  = (int)($orderInfo['order_status_id'] ?? 0);
        $ocStatusId       = $this->mapStatusToOrderStatusId($tbankStatus, $orderStoreId);
        $existingProgress = trim((string)($tx['order_sync_progress'] ?? ''));
        $planKey          = $tbankStatus . ':' . $ocStatusId . ':' . $nextConfirmed . ':' . $nextRefunded;

        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        $procRaw           = $this->getStoreConfigValue($orderStoreId, 'config_processing_status', [2]);
        $compRaw           = $this->getStoreConfigValue($orderStoreId, 'config_complete_status', [5]);
        $affiliateAuto     = (bool)$this->getStoreConfigValue($orderStoreId, 'config_affiliate_auto', false);
        $procStatusIds     = self::normalizeStatusIdList($procRaw, [2]);
        $completeStatusIds = self::normalizeStatusIdList($compRaw, [5]);
        $stockStatusIds    = array_values(array_unique(array_merge($procStatusIds, $completeStatusIds)));
        if (empty($stockStatusIds)) {
            $stockStatusIds = [2, 5];
        }

        $model   = $this->model_extension_payment_tbank;
        $adapter = [
            'select'        => static function (string $sql) use ($model) {
                return $model->executeRawSelect($sql);
            },
            'execute'       => static function (string $sql) use ($model): bool {
                return $model->executeRawWrite($sql);
            },
            'escape'        => static function (string $val) use ($model): string {
                return $model->escapeValue($val);
            },
            'save_progress' => static function (array $plan) use ($model, $paymentId): bool {
                return $model->saveOrderSyncProgress($paymentId, $plan);
            },
        ];

        // 1. Native-first path ONLY when NO interrupted order_sync_progress exists!
        // OpenCart 3's addOrderHistory() executes coupon/total confirm() and product/option stock deductions BEFORE
        // updating oc_order.order_status_id. Therefore, once a native snapshot is persisted, ANY retry MUST enter
        // crash-recovery mode (executeOrderSyncPlan) instead of calling addOrderHistory() again — even if
        // oc_order.order_status_id has not changed yet!
        if ($existingProgress === '') {
            if ($paymentId !== '' && $ocStatusId > 0 && $currentOcStatus !== $ocStatusId) {
                $nativeSnap = TbankApi::buildNativeTransitionSnapshot([
                    'db_prefix'         => DB_PREFIX,
                    'order_id'          => $orderId,
                    'plan_key'          => $planKey,
                    'current_oc_status' => $currentOcStatus,
                    'target_oc_status'  => $ocStatusId,
                    'stock_status_ids'  => $stockStatusIds,
                ], $adapter);
                if (!$model->saveOrderSyncProgress($paymentId, $nativeSnap)) {
                    throw new \RuntimeException('Failed to persist pre-transition native snapshot');
                }
            }
            $this->syncOpenCartOrderStatus($orderId, $tbankStatus, $comment, $amountKop, $paymentId);
            return;
        }

        // 2. Crash recovery path: finish interrupted native snapshot (whether oc_order changed or NOT yet)
        // or interrupted CLI/HTTP/Admin plan using ledger-backed per-item atomic stock sync.
        $selfRef = $this;
        $adapter['write_history'] = static function (array $plan, int $histStatusId) use ($selfRef, $orderId, $tbankStatus, $comment, $amountKop, $paymentId): bool {
            // oc_order.order_status_id is already at target status after Step 1, so OpenCart addOrderHistory
            // records history, sends customer e-mail (if enabled), and fires events WITHOUT touching stock or coupons again.
            $selfRef->syncOpenCartOrderStatus($orderId, $tbankStatus, $comment, $amountKop, $paymentId);
            return true;
        };

        $planRes = TbankApi::executeOrderSyncPlan([
            'db_prefix'              => DB_PREFIX,
            'order_id'               => $orderId,
            'payment_id'             => $paymentId,
            'plan_key'               => $planKey,
            'current_oc_status'      => $currentOcStatus,
            'target_oc_status'       => $ocStatusId,
            'stock_status_ids'       => $stockStatusIds,
            'existing_progress_json' => $existingProgress,
            'history_comment'        => $comment,
        ], $adapter);

        if (empty($planRes['ok'])) {
            if (!empty($planRes['needs_reconcile']) && $paymentId !== '') {
                $model->updateTransaction($paymentId, ['reconcile_required' => 1]);
                $model->recordReconcileBackoff($paymentId, (int)($tx['reconcile_attempts'] ?? 0));
                $model->addLog('WARNING', 'STOCK_MYISAM_AMBIGUOUS_RECOVERY', [
                    'payment_id' => $paymentId,
                    'order_id'   => $orderId,
                    'stage'      => (string)($planRes['stage'] ?? 'ambiguous_myisam_stock'),
                ], $orderId, $paymentId);
            }
            throw new \RuntimeException('Order sync plan failed at stage: ' . (string)($planRes['stage'] ?? 'unknown'));
        }

        // 3. After st=1, sk=1, hd=1 are checkpointed in order_sync_progress, reconcile coupons/vouchers/rewards/credit
        // and affiliate commission (strictly respecting config_affiliate_auto and propagating write errors so
        // order_sync_progress & reconcile_required=1 are preserved until extras succeed!).
        if (!empty($planRes['plan']) && is_array($planRes['plan']) && !empty($planRes['plan']['nr'])) {
            $recFromStatus = (int)($planRes['plan']['fr'] ?? 0);
            $recToStatus   = (int)($planRes['plan']['to'] ?? $ocStatusId);
            $this->reconcileOrderTotalsAfterCrash(
                $orderId,
                $recFromStatus,
                $recToStatus > 0 ? $recToStatus : $ocStatusId,
                $stockStatusIds,
                $completeStatusIds,
                $affiliateAuto
            );
        }
    }

    private function chargeSavedCard(int $orderId, int $storeId, array $card, int $savedCardId, array $init, bool $isRepay): void
    {
        $paymentId = (string)$init['payment_id'];
        $tx = $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId);
        if (!$tx || (int)$tx['order_id'] !== $orderId) {
            $this->sendSavedCardPending($paymentId);
            return;
        }
        try {
            $api = $this->createApiClient($storeId, (string)$tx['terminal_key']);
        } catch (\RuntimeException $error) {
            $this->sendSavedCardPending($paymentId);
            return;
        }
        if (!$this->model_extension_payment_tbank->beginSavedCardCharge($orderId, $paymentId)) {
            $this->sendSavedCardPending($paymentId);
            return;
        }
        $clientIp = (string)($this->request->server['REMOTE_ADDR'] ?? '');
        $result = $api->charge($paymentId, (string)$card['rebill_id'], $clientIp !== '' ? $clientIp : null);
        $this->finalizeSavedCardCharge($orderId, $storeId, $card, $savedCardId, $paymentId, (int)$init['amount_kop'], $result, $api, $isRepay);
    }

    private function sendSavedCardPending(string $paymentId): void
    {
        $this->sendJson([
            'success' => true,
            'pending' => true,
            'reconcile_required' => true,
            'channel' => 'card',
            'payment_id' => $paymentId,
            'message' => 'Ожидаем подтверждения банка по оплате сохранённой картой.',
        ]);
    }

    /**
     * Unified, security-hardened finalizer for 1-Click saved-card Charge (+ fallback GetState) used by both pay() and repay().
     * Enforces TbankApi::extractGatewayAmountKop() + TbankApi::validateConfirmedGatewayAmount() on the authoritative
     * bank response (Charge or GetState, without inheriting stale Charge.Amount into GetState), never substitutes
     * local expected amount, and builds the customer paid/redirect response strictly from the persisted DB row.
     */
    private function finalizeSavedCardCharge(
        int $orderId,
        int $orderStoreId,
        array $card,
        int $savedCardId,
        string $paymentId,
        int $expectedAmountKop,
        array $chargeRes,
        TbankApi $api,
        bool $isRepay
    ): void {
        $chargeStatus   = strtoupper(trim((string)($chargeRes['Status'] ?? '')));
        $authPayload    = $chargeRes;
        $authSource     = 'Charge';
        if (empty($chargeRes['Success']) || !in_array($chargeStatus, TbankApi::RESOLVED_CHARGE_STATUSES, true)) {
            // An error can be returned after the bank accepted Charge. An open Init is not proof of a decline.
            $stateRes = $api->getState($paymentId);
            $chargeStatus = strtoupper(trim((string)($stateRes['Status'] ?? '')));
            if (empty($stateRes['Success']) || !in_array($chargeStatus, TbankApi::RESOLVED_CHARGE_STATUSES, true)) {
                $this->sendSavedCardPending($paymentId);
                return;
            }
            $authPayload = $stateRes;
            $authSource = 'GetState';
        }

        if (!empty($authPayload['Success']) && in_array($chargeStatus, ['AUTHORIZED', 'CONFIRMED'], true)) {
            $whLockKey  = 'tbank_wh_' . substr($paymentId, 0, 32);
            $whLocked   = $this->model_extension_payment_tbank->acquireAdvisoryLock($whLockKey, 5);
            if (!$whLocked) {
                $this->sendSavedCardPending($paymentId);
                return;
            }
            $amtInvalid = false;
            try {
                $freshTx      = $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId);
                $prevState    = strtoupper((string)($freshTx['status'] ?? ''));
                if (!$freshTx || TbankApi::isStatusRegression($prevState, $chargeStatus)) {
                    $this->sendSavedCardPending($paymentId);
                    return;
                }
                $txExpected   = (int)($freshTx['amount'] ?? $expectedAmountKop);
                $txPayType    = strtoupper(trim((string)($freshTx['pay_type'] ?? 'O')));
                $txAmountMode = strtolower(trim((string)($freshTx['amount_mode'] ?? 'full')));
                $bankAmtKop   = TbankApi::extractGatewayAmountKop($authPayload);

                $isUnverified = ($txAmountMode === 'unverified_webhook' || $txExpected <= 0);
                $amtCheck     = $isUnverified
                    ? ['ok' => false, 'code' => 'unverified', 'reason' => 'unverified_tx']
                    : TbankApi::validateTransactionAmount($freshTx, $chargeStatus, $bankAmtKop);

                if (empty($amtCheck['ok'])) {
                    $amtInvalid = true;
                    $this->model_extension_payment_tbank->updateTransaction($paymentId, [
                        'reconcile_required' => 1,
                    ]);
                    $this->model_extension_payment_tbank->recordReconcileBackoff(
                        $paymentId,
                        (int)($freshTx['reconcile_attempts'] ?? 0)
                    );
                    $isMismatch = (($amtCheck['code'] ?? '') === 'mismatch');
                    $logPrefix  = $isRepay ? 'REPAY_CHARGE_AMOUNT_' : 'CHARGE_AMOUNT_';
                    $this->model_extension_payment_tbank->addLog('WARNING', $logPrefix . ($isMismatch ? 'MISMATCH' : 'MISSING'), [
                        'source'          => $authSource,
                        'card_id'         => $savedCardId,
                        'bank_status'     => $chargeStatus,
                        'expected_amount' => $txExpected,
                        'bank_amount'     => $bankAmtKop,
                        'reason'          => (string)($amtCheck['reason'] ?? 'invalid_amount'),
                    ], $orderId, $paymentId);
                } else {
                    $confirmedAmtKop = (int)$bankAmtKop;
                    $upd = [
                        'status'    => $chargeStatus,
                        'pan'       => (string)$card['pan'],
                        'card_id'   => (string)$card['tbank_card_id'],
                        'rebill_id' => (string)$card['rebill_id'],
                    ];
                    if ($chargeStatus === 'CONFIRMED') {
                        $upd += TbankApi::captureAccounting($freshTx, $confirmedAmtKop);
                    }
                    $this->model_extension_payment_tbank->updateTransaction($paymentId, $upd);

                    $nextConfCharge = $chargeStatus === 'CONFIRMED' ? $confirmedAmtKop : (int)($freshTx['confirmed_amount'] ?? 0);
                    $nextRefCharge  = TbankApi::cancelledAmount($freshTx, $chargeStatus);
                    $syncDone = (
                        empty($freshTx['reconcile_required'])
                        && strtoupper((string)($freshTx['order_sync_status'] ?? '')) === $chargeStatus
                        && (int)($freshTx['order_sync_confirmed'] ?? 0) === $nextConfCharge
                        && trim((string)($freshTx['order_sync_progress'] ?? '')) === ''
                    );
                    if ($prevState !== $chargeStatus || !$syncDone) {
                        $labelPrefix = $isRepay ? 'Т-Банк (доплата в 1 клик)' : 'Т-Банк (оплата в 1 клик)';
                        $techComment = sprintf(
                            '%s: статус %s · PaymentId: %s · Сумма: %.2f · Карта: %s',
                            $labelPrefix,
                            $chargeStatus,
                            $paymentId,
                            $confirmedAmtKop / 100,
                            (string)$card['pan']
                        );
                        try {
                            $this->syncOpenCartOrderStatusWithPlan(
                                $freshTx ?: [],
                                $orderId,
                                $chargeStatus,
                                $techComment,
                                $confirmedAmtKop,
                                $paymentId,
                                $nextConfCharge,
                                $nextRefCharge
                            );
                            $this->model_extension_payment_tbank->markOrderSyncCompleted(
                                $paymentId,
                                $chargeStatus,
                                $nextConfCharge,
                                $nextRefCharge
                            );
                        } catch (\Throwable $syncErr) {
                            $this->model_extension_payment_tbank->updateTransaction($paymentId, [
                                'reconcile_required' => 1,
                            ]);
                            $this->model_extension_payment_tbank->addLog('ERROR', $isRepay ? 'REPAY_CHARGE_ORDER_SYNC_FAILED' : 'CHARGE_ORDER_SYNC_FAILED', [
                                'payment_id' => $paymentId,
                                'order_id'   => $orderId,
                                'status'     => $chargeStatus,
                                'error'      => $syncErr->getMessage(),
                            ], $orderId, $paymentId);
                        }
                    }
                }
            } finally {
                if ($whLocked) {
                    $this->model_extension_payment_tbank->releaseAdvisoryLock($whLockKey);
                }
            }

            $persistedTx = $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId);
            $dbStatus    = strtoupper(trim((string)($persistedTx['status'] ?? '')));
            $dbReconcile = !empty($persistedTx['reconcile_required']);
            $isPaid      = !$amtInvalid && !$dbReconcile && in_array($dbStatus, ['AUTHORIZED', 'CONFIRMED'], true);

            if ($isPaid) {
                $this->scheduleSilentCertMaintenance();
                $this->sendJson([
                    'success'            => true,
                    'paid'               => true,
                    'reconcile_required' => false,
                    'channel'            => 'card',
                    'payment_id'         => $paymentId,
                    'status'             => $dbStatus,
                    'redirect'           => str_replace('&amp;', '&', $this->url->link('extension/payment/tbank/success', $isRepay ? self::repayReturnQuery($orderId) : '', true)),
                ]);
                return;
            }

            $this->sendJson([
                'success'            => false,
                'paid'               => false,
                'reconcile_required' => true,
                'channel'            => 'card',
                'payment_id'         => $paymentId,
                'status'             => $dbStatus,
                'error'              => $amtInvalid
                    ? 'Банк вернул неподтверждённую или отличающуюся сумму списания. Платёж передан на сверку — не повторяйте оплату и дождитесь подтверждения.'
                    : 'Платёж требует дополнительной сверки с банком — не повторяйте оплату и дождитесь подтверждения.',
            ]);
            return;
        }

        $model = $this->model_extension_payment_tbank;
        $tx = $model->getTransactionByPaymentId($paymentId);
        if (!$tx) {
            $this->sendSavedCardPending($paymentId);
            return;
        }
        $this->applyGatewayStatusUpdate($tx, $chargeStatus, TbankApi::extractGatewayAmountKop($authPayload), 'Т-Банк (оплата сохранённой картой)');
        $persisted = $model->getTransactionByPaymentId($paymentId);
        if (!$persisted || !empty($persisted['reconcile_required']) || trim((string)($persisted['order_sync_progress'] ?? '')) !== ''
            || !in_array($persisted['status'], ['REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED', 'REVERSED'], true)) {
            $this->sendSavedCardPending($paymentId);
            return;
        }
        $model->updateTransaction($paymentId, ['error_code' => (string)($chargeRes['ErrorCode'] ?? '')]);
        $errMsg = (string)($authPayload['Message'] ?? $authPayload['Details'] ?? $chargeRes['Message'] ?? $chargeRes['Details'] ?? ($chargeStatus !== '' ? ('статус банка: ' . $chargeStatus) : 'Банк отклонил автосписание по сохранённой карте.'));
        $this->model_extension_payment_tbank->addLog('WARNING', $isRepay ? 'RepayCharge:Failed' : 'Charge:Failed', [
            'card_id'    => $savedCardId,
            'status'     => $chargeStatus,
            'error_code' => (string)($authPayload['ErrorCode'] ?? $chargeRes['ErrorCode'] ?? ''),
            'message'    => $errMsg,
        ], $orderId, $paymentId);
        $this->sendJson([
            'success'              => false,
            'fallback_to_new_card' => true,
            'error'                => 'Не удалось списать с сохранённой карты (' . $errMsg . '). Вы переключены на оплату новой картой — нажмите кнопку оплаты ещё раз.',
        ]);
    }

    /**
     * Normalizes an OpenCart status-ID config value (array, JSON string, CSV, or scalar int) into an int[] list.
     *
     * @param mixed $raw
     * @param int[] $fallback
     * @return int[]
     */
    private static function normalizeStatusIdList($raw, array $fallback): array
    {
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed !== '' && ($trimmed[0] === '[' || $trimmed[0] === '{')) {
                $dec = json_decode($trimmed, true);
                if (is_array($dec)) {
                    $raw = $dec;
                }
            } elseif ($trimmed !== '') {
                $raw = explode(',', $trimmed);
            }
        } elseif (is_int($raw) || is_float($raw)) {
            $raw = [(int)$raw];
        }
        if (!is_array($raw)) {
            return $fallback;
        }
        $ids = [];
        foreach ($raw as $v) {
            $iv = (int)$v;
            if ($iv > 0) {
                $ids[] = $iv;
            }
        }
        $ids = array_values(array_unique($ids));
        return !empty($ids) ? $ids : $fallback;
    }

    /**
     * Idempotent reconciliation of OpenCart order-total hooks (coupon, voucher, reward, credit)
     * and affiliate commission when recovering from a mid-addOrderHistory() crash.
     *
     * Note: OpenCart 3's Controller base class implements __get() WITHOUT __isset(), so
     * isset($this->model_*) always returns false! Always resolve loaded models via $this->registry->get().
     */
    private function reconcileOrderTotalsAfterCrash(int $orderId, int $fromStatusId, int $toStatusId, array $stockStatusIds, array $completeStatusIds = [5], bool $affiliateAuto = false): void
    {
        if ($orderId <= 0 || $fromStatusId === $toStatusId || $toStatusId <= 0) {
            return;
        }
        $wasIn            = ($fromStatusId > 0 && in_array($fromStatusId, $stockStatusIds, true));
        $willBeIn         = in_array($toStatusId, $stockStatusIds, true);
        $wasComplete      = ($fromStatusId > 0 && in_array($fromStatusId, $completeStatusIds, true));
        $willBeComplete   = in_array($toStatusId, $completeStatusIds, true);
        $shouldConfirm    = ($fromStatusId === 0 && $toStatusId > 0 && $willBeIn) || (!$wasIn && $willBeIn);
        $shouldUnconf     = ($wasIn && !$willBeIn);
        $shouldCreditAff  = $affiliateAuto && ((!$wasIn && $willBeIn) || (!$wasComplete && $willBeComplete));
        $shouldReverseAff = ($wasIn && !$willBeIn);
        if (!$shouldConfirm && !$shouldUnconf && !$shouldCreditAff && !$shouldReverseAff) {
            return;
        }

        $orderInfo = $this->model_checkout_order->getOrder($orderId);
        if (!is_array($orderInfo) || empty($orderInfo)) {
            $orderInfo = ['order_id' => $orderId];
        }
        if (!array_key_exists('affiliate_id', $orderInfo) || !array_key_exists('commission', $orderInfo) || !array_key_exists('customer_id', $orderInfo)) {
            $oRows = $this->model_extension_payment_tbank->executeRawSelect(
                "SELECT `customer_id`, `affiliate_id`, `commission` FROM `" . DB_PREFIX . "order` WHERE `order_id` = '" . $orderId . "' LIMIT 1"
            );
            if ($oRows === false || !is_array($oRows)) {
                throw new \RuntimeException('Order extras reconciliation failed: order_select_failed');
            }
            if (!empty($oRows)) {
                $orderInfo['customer_id']  = (int)($oRows[0]['customer_id'] ?? 0);
                $orderInfo['affiliate_id'] = (int)($oRows[0]['affiliate_id'] ?? 0);
                $orderInfo['commission']   = (float)($oRows[0]['commission'] ?? 0);
            }
        }

        if ($shouldConfirm || $shouldUnconf) {
            $totals = $this->model_extension_payment_tbank->executeRawSelect(
                "SELECT * FROM `" . DB_PREFIX . "order_total` WHERE `order_id` = '" . $orderId . "' ORDER BY `sort_order` ASC"
            );
            if ($totals === false || !is_array($totals)) {
                throw new \RuntimeException('Order extras reconciliation failed: order_total_select_failed');
            }
            if (!empty($totals)) {
                $orderCustId = (int)($orderInfo['customer_id'] ?? 0);
                foreach ($totals as $ot) {
                    $code = preg_replace('/[^a-z0-9_]/i', '', (string)($ot['code'] ?? ''));
                    if (!in_array($code, ['coupon', 'voucher', 'reward', 'credit'], true)) {
                        continue;
                    }
                    if ($shouldConfirm) {
                        // Skip if already recorded in OpenCart history table to guarantee single execution
                        if ($code === 'coupon') {
                            $chk = $this->model_extension_payment_tbank->executeRawSelect(
                                "SELECT `coupon_history_id` FROM `" . DB_PREFIX . "coupon_history` WHERE `order_id` = '" . $orderId . "' LIMIT 1"
                            );
                            if ($chk === false || !is_array($chk)) {
                                throw new \RuntimeException('Order extras reconciliation failed: coupon_check_select_failed');
                            }
                            if (!empty($chk)) {
                                continue;
                            }
                        } elseif ($code === 'voucher') {
                            $chk = $this->model_extension_payment_tbank->executeRawSelect(
                                "SELECT `voucher_history_id` FROM `" . DB_PREFIX . "voucher_history` WHERE `order_id` = '" . $orderId . "' LIMIT 1"
                            );
                            if ($chk === false || !is_array($chk)) {
                                throw new \RuntimeException('Order extras reconciliation failed: voucher_check_select_failed');
                            }
                            if (!empty($chk)) {
                                continue;
                            }
                        } elseif ($code === 'reward') {
                            $chk = $this->model_extension_payment_tbank->executeRawSelect(
                                "SELECT `customer_reward_id` FROM `" . DB_PREFIX . "customer_reward` WHERE `order_id` = '" . $orderId . "' LIMIT 1"
                            );
                            if ($chk === false || !is_array($chk)) {
                                throw new \RuntimeException('Order extras reconciliation failed: reward_check_select_failed');
                            }
                            if (!empty($chk)) {
                                continue;
                            }
                        } elseif ($code === 'credit') {
                            $chk = $this->model_extension_payment_tbank->executeRawSelect(
                                "SELECT `customer_transaction_id` FROM `" . DB_PREFIX . "customer_transaction` " .
                                "WHERE `order_id` = '" . $orderId . "' AND `customer_id` = '" . $orderCustId . "' AND `amount` < 0 LIMIT 1"
                            );
                            if ($chk === false || !is_array($chk)) {
                                throw new \RuntimeException('Order extras reconciliation failed: credit_check_select_failed');
                            }
                            if (!empty($chk)) {
                                continue;
                            }
                        }
                        $this->load->model('extension/total/' . $code);
                        $prop     = 'model_extension_total_' . $code;
                        $totModel = $this->registry->get($prop);
                        if (is_object($totModel) && (method_exists($totModel, 'confirm') || isset($totModel->confirm))) {
                            $fraudStatusId = $totModel->confirm($orderInfo, $ot);
                            if ((int)$fraudStatusId > 0) {
                                throw new \RuntimeException('Order extras reconciliation requires review: ' . $code . '_declined');
                            }
                        } else {
                            throw new \RuntimeException('Order extras reconciliation failed: ' . $code . '_confirm_unavailable');
                        }
                    } elseif ($shouldUnconf) {
                        $this->load->model('extension/total/' . $code);
                        $prop     = 'model_extension_total_' . $code;
                        $totModel = $this->registry->get($prop);
                        if (is_object($totModel) && (method_exists($totModel, 'unconfirm') || isset($totModel->unconfirm))) {
                            $totModel->unconfirm($orderId);
                        } else {
                            throw new \RuntimeException('Order extras reconciliation failed: ' . $code . '_unconfirm_unavailable');
                        }
                    }
                }
            }
        }

        // Idempotent affiliate commission reconciliation strictly gated by OpenCart's config_affiliate_auto setting.
        // Filters oc_customer_transaction by customer_id = affiliate_id AND amount > 0 so customer store credit
        // debits (amount < 0) never block affiliate commission, and propagates DB write failures so order sync
        // stays on reconcile_required=1 instead of silently dropping commissions.
        $affiliateId = (int)($orderInfo['affiliate_id'] ?? 0);
        $commission  = (float)($orderInfo['commission'] ?? 0);
        if ($affiliateId > 0 && $commission > 0) {
            if ($shouldCreditAff) {
                $affChk = $this->model_extension_payment_tbank->executeRawSelect(
                    "SELECT `customer_transaction_id` FROM `" . DB_PREFIX . "customer_transaction` " .
                    "WHERE `order_id` = '" . $orderId . "' AND `customer_id` = '" . $affiliateId . "' AND `amount` > 0 LIMIT 1"
                );
                if ($affChk === false || !is_array($affChk)) {
                    throw new \RuntimeException('Order extras reconciliation failed: affiliate_check_select_failed');
                }
                if (empty($affChk)) {
                    $credited = false;
                    $this->load->model('account/customer');
                    $custModel = $this->registry->get('model_account_customer');
                    if (is_object($custModel) && (method_exists($custModel, 'addTransaction') || isset($custModel->addTransaction))) {
                        // A native model may write the credit before a notification fails.
                        // Let the next reconciliation check the ledger before attempting it again.
                        $custModel->addTransaction(
                            $affiliateId,
                            'Order ID: #' . $orderId,
                            $commission,
                            $orderId
                        );
                        $credited = true;
                    }
                    if (!$credited) {
                        $okAff = $this->model_extension_payment_tbank->executeRawWrite(
                            "INSERT INTO `" . DB_PREFIX . "customer_transaction` SET " .
                            "`customer_id` = '" . $affiliateId . "', " .
                            "`order_id` = '" . $orderId . "', " .
                            "`description` = '" . $this->model_extension_payment_tbank->escapeValue('Order ID: #' . $orderId) . "', " .
                            "`amount` = '" . (float)$commission . "', " .
                            "`date_added` = NOW()"
                        );
                        if (!$okAff) {
                            throw new \RuntimeException('Order extras reconciliation failed: affiliate_credit_write_failed');
                        }
                    }
                }
            } elseif ($shouldReverseAff) {
                $okRev = $this->model_extension_payment_tbank->executeRawWrite(
                    "DELETE FROM `" . DB_PREFIX . "customer_transaction` " .
                    "WHERE `order_id` = '" . $orderId . "' AND `customer_id` = '" . $affiliateId . "' AND `amount` > 0"
                );
                if (!$okRev) {
                    throw new \RuntimeException('Order extras reconciliation failed: affiliate_reverse_write_failed');
                }
            }
        }
    }

    private function syncOpenCartOrderStatus(int $orderId, string $tbankStatus, string $comment, int $amountKop = 0, string $paymentId = ''): void
    {
        $tbankStatus = strtoupper($tbankStatus);
        $trackedStatuses = [
            'AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'REFUNDED', 'REVERSED',
            'PARTIAL_REVERSED', 'REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED',
        ];
        if (!in_array($tbankStatus, $trackedStatuses, true)) {
            return;
        }

        $this->load->model('checkout/order');
        $this->load->model('extension/payment/tbank');

        $failStatuses = ['REJECTED', 'CANCELED', 'DEADLINE_EXPIRED', 'ATTEMPTS_EXPIRED'];
        if (in_array($tbankStatus, $failStatuses, true) && $this->model_extension_payment_tbank->hasPaidTransaction($orderId, $paymentId)) {
            $this->model_extension_payment_tbank->addLog('INFO', 'SKIP_STALE_FAIL_OVERWRITE', [
                'order_id'   => $orderId,
                'payment_id' => $paymentId,
                'status'     => $tbankStatus,
            ], $orderId, $paymentId !== '' ? $paymentId : null);
            return;
        }

        $orderInfo    = $this->model_checkout_order->getOrder($orderId);
        $orderStoreId = (int)($orderInfo['store_id'] ?? $this->config->get('config_store_id'));
        $ocStatusId   = $this->mapStatusToOrderStatusId($tbankStatus, $orderStoreId);
        if ($ocStatusId > 0) {
            $notifyCustomer = $this->resolveNotifyForStatus($tbankStatus, $orderStoreId);
            if ($notifyCustomer) {
                $payment = $paymentId !== '' ? $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId) : null;
                $currSym = $this->resolveBankCurrencySymbol($payment ?? [], $orderStoreId);
                $customerComment = self::buildCustomerStatusComment($tbankStatus, $amountKop, $currSym);
                $this->model_checkout_order->addOrderHistory(
                    $orderId,
                    $ocStatusId,
                    $customerComment !== '' ? $customerComment : $comment,
                    true
                );
                // Keep full technical PaymentId / PAN audit silently in order history for store managers
                if ($customerComment !== '' && $customerComment !== $comment) {
                    $this->model_extension_payment_tbank->addSilentOrderHistory($orderId, $ocStatusId, $comment);
                }
            } else {
                $this->model_checkout_order->addOrderHistory($orderId, $ocStatusId, $comment, false);
            }
            return;
        }

        // Configured as "0 = Do not change order status": preserve current status and log silent history note
        $curStatus = (int)($orderInfo['order_status_id'] ?? 0);
        if ($curStatus > 0) {
            $this->model_extension_payment_tbank->addSilentOrderHistory(
                $orderId,
                $curStatus,
                $comment . ' (статус заказа не изменялся по настройке модуля)'
            );
        }
    }

    /**
     * Human-friendly customer comment sent inside OpenCart order status e-mail notifications (notify=1).
     */
    private static function buildCustomerStatusComment(string $tbankStatus, int $amountKop, string $currSymbol = '₽'): string
    {
        $amountStr = $amountKop > 0
            ? number_format($amountKop / 100, 2, '.', ' ') . ' ' . $currSymbol
            : '';

        switch (strtoupper($tbankStatus)) {
            case 'AUTHORIZED':
                return $amountStr !== ''
                    ? 'Оплата по заказу на сумму ' . $amountStr . ' получена, заказ передан в обработку.'
                    : 'Оплата по заказу получена, заказ передан в обработку.';
            case 'CONFIRMED':
                return $amountStr !== ''
                    ? 'Оплата по заказу на сумму ' . $amountStr . ' подтверждена. Благодарим за покупку!'
                    : 'Оплата по заказу подтверждена. Благодарим за покупку!';
            case 'PARTIAL_REFUNDED':
                return $amountStr !== ''
                    ? 'Оформлен частичный возврат средств на сумму ' . $amountStr . '. Деньги поступят на карту в течение нескольких рабочих дней.'
                    : 'Оформлен частичный возврат средств. Деньги поступят на карту в течение нескольких рабочих дней.';
            case 'REFUNDED':
            case 'REVERSED':
            case 'PARTIAL_REVERSED':
                return $amountStr !== ''
                    ? 'Оформлен возврат оплаты по заказу (' . $amountStr . '). Средства поступят на карту в течение нескольких рабочих дней.'
                    : 'Оформлен возврат оплаты по заказу. Средства поступят на карту в течение нескольких рабочих дней.';
            case 'REJECTED':
            case 'CANCELED':
            case 'DEADLINE_EXPIRED':
            case 'ATTEMPTS_EXPIRED':
                return 'Оплата по заказу не была завершена.';
            default:
                return '';
        }
    }

    private function resolveNotifyForStatus(string $tbankStatus, int $storeId = 0): bool
    {
        switch (strtoupper($tbankStatus)) {
            case 'AUTHORIZED':
                return !empty($this->getStoreSettingValue($storeId, 'payment_tbank_notify_authorized', false));
            case 'CONFIRMED':
                return $this->hasStoreSetting($storeId, 'payment_tbank_notify_confirmed')
                    ? !empty($this->getStoreSettingValue($storeId, 'payment_tbank_notify_confirmed', true))
                    : true;
            case 'REFUNDED':
            case 'PARTIAL_REFUNDED':
                return true;
            default:
                return false;
        }
    }

    /**
     * OpenCart 3 Native Event Handler: catalog/view/account/account/after
     * Adds "Мои сохранённые карты (Т-Банк)" link into customer Account page (Zero-OCMOD).
     */
    public function onAccountMenuAfter(&$route, &$data, &$output): void
    {
        if (
            !is_string($output)
            || $output === ''
            || strpos($output, 'tbank-account-cards-item') !== false
            || !$this->config->get('payment_tbank_status')
            || !$this->cfgBool('payment_tbank_enable_saved_cards', false)
            || !$this->customer->isLogged()
        ) {
            return;
        }

        try {
            $cardsUrl = htmlspecialchars($this->url->link('extension/payment/tbank/cards', '', true), ENT_QUOTES, 'UTF-8');
            $itemHtml = '<li class="tbank-account-cards-item"><a href="' . $cardsUrl . '">Мои сохранённые карты (Т-Банк)</a></li>';

            if (preg_match('/<ul\b[^>]*\bclass="[^"]*\blist-unstyled\b[^"]*"[^>]*>/i', $output)) {
                $output = preg_replace('/(<ul\b[^>]*\bclass="[^"]*\blist-unstyled\b[^"]*"[^>]*>)/i', '$1' . $itemHtml, $output, 1);
                return;
            }
            $footerPos = stripos($output, '<footer');
            if ($footerPos !== false) {
                $box = '<div class="container tbank-account-cards-item" style="margin:12px auto;"><a href="' . $cardsUrl . '" class="btn btn-default">Мои сохранённые карты (Т-Банк)</a></div>';
                $output = substr_replace($output, $box . '<footer', $footerPos, 7);
            }
        } catch (\Throwable $e) {
            // Never break account page render
        }
    }

    /**
     * Customer Account page: Saved Cards management (/index.php?route=extension/payment/tbank/cards).
     */
    public function cards(): void
    {
        if (!$this->customer->isLogged()) {
            $this->session->data['redirect'] = $this->url->link('extension/payment/tbank/cards', '', true);
            $this->response->redirect($this->url->link('account/login', '', true));
            return;
        }

        if (!$this->config->get('payment_tbank_status') || !$this->cfgBool('payment_tbank_enable_saved_cards', false)) {
            $this->response->redirect($this->url->link('account/account', '', true));
            return;
        }

        $this->load->model('extension/payment/tbank');
        $this->model_extension_payment_tbank->ensureSavedCardsTable();

        $customerId     = (int)$this->customer->getId();
        $activeTerminal = trim((string)$this->getStoreSettingValue((int)$this->config->get('config_store_id'), 'payment_tbank_terminal_key', ''));
        $rawCards       = $this->model_extension_payment_tbank->getCustomerCards($customerId, $activeTerminal);

        // Safe non-fatal reconciliation against T-Bank /v2/GetCardList (scoped strictly to current terminal_key)
        if (!empty($rawCards)) {
            try {
                $api      = $this->createApiClient();
                $apiCards = $api->getCardList($this->buildCustomerKey($customerId));
                if (is_array($apiCards) && !array_key_exists('ErrorCode', $apiCards) && !array_key_exists('Success', $apiCards) && (empty($apiCards) || isset($apiCards[0]))) {
                    $activeById = [];
                    $validList  = true;
                    foreach ($apiCards as $ac) {
                        if (!is_array($ac) || empty($ac['CardId'])) {
                            $validList = false;
                            continue;
                        }
                        if (strtoupper((string)($ac['Status'] ?? 'A')) === 'A') {
                            $activeById[(string)$ac['CardId']] = $ac;
                        }
                    }
                    if ($validList) {
                        foreach ($rawCards as $localRow) {
                            $tbId = (string)($localRow['tbank_card_id'] ?? '');
                            if ($tbId !== '' && !isset($activeById[$tbId])) {
                                $this->model_extension_payment_tbank->deleteCustomerCard((int)$localRow['card_id'], $customerId, $activeTerminal);
                            } elseif ($tbId !== '' && isset($activeById[$tbId])) {
                                $remote  = $activeById[$tbId];
                                $updMeta = [];
                                if (!empty($remote['Pan']) && (string)$remote['Pan'] !== (string)$localRow['pan']) {
                                    $updMeta['pan'] = substr((string)$remote['Pan'], 0, 32);
                                }
                                if (!empty($remote['ExpDate']) && (string)$remote['ExpDate'] !== (string)($localRow['exp_date'] ?? '')) {
                                    $updMeta['exp_date'] = substr((string)$remote['ExpDate'], 0, 8);
                                }
                                if (!empty($updMeta)) {
                                    $this->model_extension_payment_tbank->updateCustomerCardMeta((int)$localRow['card_id'], $customerId, $updMeta, $activeTerminal);
                                }
                            }
                        }
                        $rawCards = $this->model_extension_payment_tbank->getCustomerCards($customerId, $activeTerminal);
                    }
                }
            } catch (\Throwable $e) {
                // Never break Saved Cards page if bank API is temporarily unreachable
            }
        }

        $cards      = [];
        foreach ($rawCards as $row) {
            $pan    = (string)($row['pan'] ?? '');
            $expRaw = (string)($row['exp_date'] ?? '');
            $cards[] = [
                'card_id'       => (int)$row['card_id'],
                'pan'           => $pan,
                'pan_short'     => self::formatMaskedPan($pan),
                'brand'         => self::detectCardBrand($pan),
                'exp_formatted' => self::formatExpDate($expRaw),
                'is_expired'    => self::isCardExpired($expRaw),
                'is_default'    => !empty($row['is_default']),
                'date_added'    => (string)($row['date_added'] ?? ''),
            ];
        }

        if (empty($this->session->data['tbank_cards_csrf']) || strlen((string)$this->session->data['tbank_cards_csrf']) < 16) {
            $this->session->data['tbank_cards_csrf'] = bin2hex(random_bytes(16));
        }

        $this->document->setTitle('Мои сохранённые карты (Т-Банк)');

        $data = [
            'heading_title'        => 'Мои сохранённые карты (Т-Банк)',
            'cards'                => $cards,
            'csrf_token'           => (string)$this->session->data['tbank_cards_csrf'],
            'url_remove_card'      => $this->url->link('extension/payment/tbank/removeCard', '', true),
            'url_set_default_card' => $this->url->link('extension/payment/tbank/setDefaultCard', '', true),
            'url_back'             => $this->url->link('account/account', '', true),
            'breadcrumbs'          => [
                ['text' => 'Главная', 'href' => $this->url->link('common/home', '', true)],
                ['text' => 'Личный кабинет', 'href' => $this->url->link('account/account', '', true)],
                ['text' => 'Сохранённые карты', 'href' => $this->url->link('extension/payment/tbank/cards', '', true)],
            ],
            'column_left'    => $this->load->controller('common/column_left'),
            'column_right'   => $this->load->controller('common/column_right'),
            'content_top'    => $this->load->controller('common/content_top'),
            'content_bottom' => $this->load->controller('common/content_bottom'),
            'footer'         => $this->load->controller('common/footer'),
            'header'         => $this->load->controller('common/header'),
        ];

        $this->response->setOutput($this->load->view('extension/payment/tbank_cards', $data));
    }

    /**
     * AJAX POST: Unlink & remove a saved card via T-Bank /v2/RemoveCard + local oc_tbank_card cleanup.
     */
    public function removeCard(): void
    {
        if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->respondPlain(405, 'METHOD_NOT_ALLOWED');
            return;
        }
        if (!$this->customer->isLogged()) {
            $this->sendJson(['success' => false, 'error' => 'Требуется авторизация.']);
            return;
        }
        $sessionCsrf = (string)($this->session->data['tbank_cards_csrf'] ?? '');
        $postedCsrf  = (string)($this->request->post['csrf_token'] ?? '');
        if ($sessionCsrf === '' || !hash_equals($sessionCsrf, $postedCsrf)) {
            $this->sendJson(['success' => false, 'error' => 'Истекла сессия страницы. Обновите страницу и повторите.']);
            return;
        }

        $cardId         = (int)($this->request->post['card_id'] ?? 0);
        $customerId     = (int)$this->customer->getId();
        $activeTerminal = trim((string)$this->getStoreSettingValue((int)$this->config->get('config_store_id'), 'payment_tbank_terminal_key', ''));
        $this->load->model('extension/payment/tbank');
        $this->model_extension_payment_tbank->ensureSavedCardsTable();

        $card = $this->model_extension_payment_tbank->getCustomerCard($cardId, $customerId, $activeTerminal);
        if (!$card) {
            $this->sendJson(['success' => false, 'error' => 'Карта не найдена.']);
            return;
        }

        if (!empty($card['tbank_card_id']) && !empty($card['customer_key'])) {
            try {
                $api = $this->createApiClient();
                $api->removeCard((string)$card['customer_key'], (string)$card['tbank_card_id']);
            } catch (\Throwable $e) {
                // Continue local removal so customer is never blocked from unlinking an expired card
            }
        }

        $newDefaultCardId = $this->model_extension_payment_tbank->deleteCustomerCard($cardId, $customerId, $activeTerminal);
        $this->sendJson(['success' => true, 'new_default_card_id' => $newDefaultCardId]);
    }

    /**
     * AJAX POST: Set a saved card as the customer's default card for 1-click checkout.
     */
    public function setDefaultCard(): void
    {
        if (($this->request->server['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->respondPlain(405, 'METHOD_NOT_ALLOWED');
            return;
        }
        if (!$this->customer->isLogged()) {
            $this->sendJson(['success' => false, 'error' => 'Требуется авторизация.']);
            return;
        }
        $sessionCsrf = (string)($this->session->data['tbank_cards_csrf'] ?? '');
        $postedCsrf  = (string)($this->request->post['csrf_token'] ?? '');
        if ($sessionCsrf === '' || !hash_equals($sessionCsrf, $postedCsrf)) {
            $this->sendJson(['success' => false, 'error' => 'Истекла сессия страницы. Обновите страницу и повторите.']);
            return;
        }

        $cardId         = (int)($this->request->post['card_id'] ?? 0);
        $customerId     = (int)$this->customer->getId();
        $activeTerminal = trim((string)$this->getStoreSettingValue((int)$this->config->get('config_store_id'), 'payment_tbank_terminal_key', ''));
        $this->load->model('extension/payment/tbank');
        $this->model_extension_payment_tbank->ensureSavedCardsTable();

        $card = $this->model_extension_payment_tbank->getCustomerCard($cardId, $customerId, $activeTerminal);
        if (!$card) {
            $this->sendJson(['success' => false, 'error' => 'Карта не найдена.']);
            return;
        }

        if (self::isCardExpired((string)($card['exp_date'] ?? ''))) {
            $this->sendJson(['success' => false, 'error' => 'Срок действия карты истёк. Выберите другую карту.']);
            return;
        }

        $this->model_extension_payment_tbank->setDefaultCustomerCard($cardId, $customerId, $activeTerminal);
        $updated = $this->model_extension_payment_tbank->getCustomerCard($cardId, $customerId, $activeTerminal);
        $this->sendJson(!empty($updated['is_default'])
            ? ['success' => true, 'default_card_id' => $cardId]
            : ['success' => false, 'error' => 'Выбор карты изменился. Проверьте список карт и повторите.']);
    }

    /**
     * OpenCart 3 Native Event Handler: catalog/view/account/order_info/after
     * Injects HMAC-signed Payment banner into customer's account order page (Zero-OCMOD).
     * Shares the exact same allowed-statuses & unpaid rules as direct /repay links (Simple / Deferred compatible).
     */
    public function onAccountOrderInfoAfter(&$route, &$data, &$output): void
    {
        if (!is_string($output) || $output === '' || strpos($output, 'tbank-repay-banner') !== false) {
            return;
        }
        $flowMode      = (string)($this->config->get('payment_tbank_flow_mode') ?: 'immediate');
        $allowPayLater = $this->cfgBool('payment_tbank_allow_pay_later', false);
        if (!$this->config->get('payment_tbank_status')) {
            return;
        }
        if (!$this->config->get('payment_tbank_repeat_pay') && !in_array($flowMode, ['deferred', 'stock_check'], true) && !$allowPayLater) {
            return;
        }
        $secret = trim((string)$this->getStoreSettingValue((int)$this->config->get('config_store_id'), 'payment_tbank_secret_key', ''));
        if ($secret === '') {
            return;
        }

        $orderId = (int)($data['order_id'] ?? ($this->request->get['order_id'] ?? 0));
        if ($orderId <= 0) {
            return;
        }

        try {
            $this->load->model('checkout/order');
            $this->load->model('extension/payment/tbank');
            $orderInfo = $this->model_checkout_order->getOrder($orderId);
            if (!$orderInfo || ($orderInfo['payment_code'] ?? '') !== 'tbank') {
                return;
            }

            $orderStoreId = (int)($orderInfo['store_id'] ?? 0);
            $latestTx     = $this->model_extension_payment_tbank->getPrimaryTransactionByOrderId($orderId);
            $access       = $this->evaluateOrderPayAccess($orderInfo, $latestTx, $orderStoreId);
            if (!$access['allowed']) {
                return;
            }

            $repayUrl = $this->buildSignedPayUrl($orderInfo, $orderStoreId);
            if ($repayUrl === '') {
                return;
            }
            $safeUrl = htmlspecialchars($repayUrl, ENT_QUOTES, 'UTF-8');

            $banner = '<div class="alert alert-info tbank-repay-banner" style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin:16px 0;padding:12px 16px;border-radius:6px;">'
                . '<span>Заказ готов к оплате через Т-Банк. Вы можете оплатить его банковской картой, по СБП или через T-Pay.</span>'
                . '<a href="' . $safeUrl . '" class="btn btn-warning" style="background:#FFDD2D;border-color:#F5D018;color:#111317;font-weight:600;white-space:nowrap;">Оплатить заказ</a>'
                . '</div>';

            // Anchor 1: Standard OpenCart & most themes (<div class="buttons ...">)
            if (preg_match('/<div\b[^>]*\bclass="[^"]*\bbuttons\b[^"]*"[^>]*>/i', $output)) {
                $output = preg_replace('/<div\b[^>]*\bclass="[^"]*\bbuttons\b[^"]*"[^>]*>/i', $banner . '$0', $output, 1);
                return;
            }
            // Anchor 2: After the last </table> (custom themes without .buttons wrapper)
            $lastTable = strripos($output, '</table>');
            if ($lastTable !== false) {
                $output = substr_replace($output, '</table>' . $banner, $lastTable, 8);
                return;
            }
            // Anchor 3: Before <footer
            $footerPos = stripos($output, '<footer');
            if ($footerPos !== false) {
                $output = substr_replace($output, $banner . '<footer', $footerPos, 7);
            }
        } catch (\Throwable $e) {
            // Never break storefront account order page
        }
    }

    /**
     * OpenCart 3 Event Handler: catalog/model/checkout/order/addOrderHistory/after
     * 1) Optional automatic two-stage Confirm (/v2/Confirm) when moving an untouched AUTHORIZED hold
     *    into the configured confirm trigger status.
     * 2) Automatic 54-FZ Closing Receipt (/cashbox/SendClosingReceipt) when moving a CONFIRMED order
     *    into the configured closing trigger status — using exact saved partial-confirm items if present.
     * Never throws or breaks status transitions.
     */
    public function onOrderHistoryAfter(&$route, &$args, &$output = null): void
    {
        $orderId       = isset($args[0]) ? (int)$args[0] : 0;
        $orderStatusId = isset($args[1]) ? (int)$args[1] : 0;

        if ($orderId <= 0 || $orderStatusId <= 0) {
            return;
        }
        if (!empty(self::$closingReceiptInProgress[$orderId])) {
            return;
        }

        self::$closingReceiptInProgress[$orderId] = true;
        $histLockKey      = 'tbank_hist_' . $orderId;
        $histLockAcquired = false;
        $payLockKey       = '';
        $payLockAcquired  = false;

        $queuedClosing = false;
        try {
            $this->load->model('checkout/order');
            $this->load->model('extension/payment/tbank');

            $orderInfo = $this->model_checkout_order->getOrder($orderId);
            if (!$orderInfo || ($orderInfo['payment_code'] ?? '') !== 'tbank') {
                return;
            }
            $orderStoreId = (int)($orderInfo['store_id'] ?? 0);
            if (!$this->getStoreSettingValue($orderStoreId, 'payment_tbank_status', false)) {
                return;
            }

            $payType          = (string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_pay_type', 'O') ?: 'O');
            $autoConfirmMode  = (string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_auto_confirm_mode', 'manual') ?: 'manual');
            $confirmTriggerId = (int)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_auto_confirm_status_id', 0);
            $wantAutoConfirm  = ($payType === 'T' && $autoConfirmMode === 'auto_on_status' && $confirmTriggerId > 0 && $orderStatusId === $confirmTriggerId);

            $fiscalEnabled    = (bool)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_fiscal_enabled', false);
            $closingMode      = (string)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_closing_receipt_mode', 'disabled');
            $closingTriggerId = (int)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_closing_receipt_status_id', 0);
            $firstMethod      = (string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_payment_method', 'full_prepayment') ?: 'full_prepayment');
            $wantAutoClosing  = (
                $fiscalEnabled &&
                $closingMode === 'auto_on_status' &&
                $closingTriggerId > 0 &&
                $orderStatusId === $closingTriggerId &&
                (int)($orderInfo['order_status_id'] ?? 0) === $closingTriggerId
            );

            if ($wantAutoClosing && $this->model_extension_payment_tbank->ensureClosingReceiptColumn() !== false) {
                $this->operations()->queueClosing($orderId, $orderStoreId, $closingTriggerId);
                $queuedClosing = true;
            }

            $allowedPayIds    = $this->getAllowedPayStatusIds($orderStoreId);
            $wantAutoPayEmail = (
                !empty($this->getStoreSettingValue($orderStoreId, 'payment_tbank_auto_email_pay_link', false)) &&
                !empty($allowedPayIds) &&
                in_array($orderStatusId, $allowedPayIds, true)
            );

            if (!$wantAutoConfirm && !$wantAutoPayEmail) {
                return;
            }

            // Cross-process MySQL advisory lock prevents parallel double-click / CRM + admin races
            $histLockAcquired = $this->model_extension_payment_tbank->acquireAdvisoryLock($histLockKey, 5);
            if (!$histLockAcquired) {
                $this->model_extension_payment_tbank->addLog('WARNING', 'ORDER_HISTORY_LOCK_BUSY', [
                    'order_id'        => $orderId,
                    'order_status_id' => $orderStatusId,
                ], $orderId);
                return;
            }

            if ($this->model_extension_payment_tbank->ensureClosingReceiptColumn() === false && ($wantAutoConfirm || $wantAutoClosing)) {
                require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
                throw new \RuntimeException(TbankApi::HOLD_SCHEMA_MESSAGE);
            }
            $tx = $this->model_extension_payment_tbank->getPrimaryTransactionByOrderId($orderId);

            // Step 0 (works BEFORE any transaction exists — ideal for Deferred / Simple approval flow):
            // Optionally email the customer their signed payment link once when moved into an allowed pay status.
            if ($wantAutoPayEmail) {
                $this->maybeAutoEmailPayLink($orderInfo, $orderStatusId, $tx, $orderStoreId);
            }

            if (!$wantAutoConfirm) {
                return;
            }

            if (!$tx) {
                return;
            }

            $paymentId = (string)($tx['payment_id'] ?? '');
            if ($paymentId === '') {
                return;
            }

            // Acquire shared per-PaymentId lock so Auto-Confirm & Auto-ClosingReceipt never race with webhook() or Admin actions
            $payLockKey      = 'tbank_wh_' . substr($paymentId, 0, 32);
            $payLockAcquired = $this->model_extension_payment_tbank->acquireAdvisoryLock($payLockKey, 5);
            if (!$payLockAcquired) {
                $this->model_extension_payment_tbank->addLog('WARNING', 'ORDER_HISTORY_PAYMENT_LOCK_BUSY', [
                    'order_id'   => $orderId,
                    'payment_id' => $paymentId,
                ], $orderId, $paymentId);
                return;
            }
            // Re-read authoritative transaction row inside per-payment lock
            $tx = $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId);
            if (!$tx || (int)$tx['order_id'] !== $orderId || !$this->storeSettings()->gatewayOptions($orderStoreId, (string)$tx['terminal_key'])) {
                $this->model_extension_payment_tbank->addLog('WARNING', 'OrderHistoryEvent:PaymentMismatch', [], $orderId, $paymentId);
                return;
            }

            // Lazy helper to construct TbankReceiptBuilder with store-specific 54-FZ settings when needed
            $buildReceiptHelper = function () use ($firstMethod, $orderStoreId): TbankReceiptBuilder {
                require_once DIR_SYSTEM . 'library/tbank/TbankReceiptBuilder.php';
                $taxClassMap = $this->getStoreSettingValue($orderStoreId, 'payment_tbank_tax_class_map', []);
                $sendBasket  = $this->hasStoreSetting($orderStoreId, 'payment_tbank_send_basket_items')
                    ? (bool)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_send_basket_items', false)
                    : true;
                $normPhone   = $this->hasStoreSetting($orderStoreId, 'payment_tbank_normalize_phone_e164')
                    ? (bool)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_normalize_phone_e164', false)
                    : true;

                $storeConfigEmail = trim((string)$this->getStoreConfigValue($orderStoreId, 'config_email', ''));
                return new TbankReceiptBuilder([
                    'ffd_version'           => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_ffd_version', '1.2') ?: '1.2',
                    'taxation'              => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_taxation', 'usn_income') ?: 'usn_income',
                    'vat_mode'              => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_vat_mode', 'single') ?: 'single',
                    'default_vat'           => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_default_vat', 'vat105') ?: 'vat105',
                    'shipping_vat'          => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_shipping_vat', 'vat105') ?: 'vat105',
                    'tax_class_map'         => is_array($taxClassMap) ? $taxClassMap : [],
                    'payment_method'        => $firstMethod,
                    'payment_object'        => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_payment_object', 'commodity') ?: 'commodity',
                    'measurement_unit'      => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_measurement_unit', 'шт') ?: 'шт',
                    'item_name_mode'        => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_receipt_item_name_mode', 'name_options') ?: 'name_options',
                    'email_company'         => trim((string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_email_company', '') ?: $storeConfigEmail)),
                    'fallback_email'        => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_fallback_email', '') ?: $storeConfigEmail,
                    'send_basket_items'     => $sendBasket,
                    'order_summary_name'    => (string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_order_summary_name', 'Оплата заказа №{order_id}') ?: 'Оплата заказа №{order_id}'),
                    'shipping_receipt_name' => (string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_shipping_receipt_name', '') ?: ''),
                    'normalize_phone_e164'  => $normPhone,
                ]);
            };

            $orderCurrSym = $this->resolveBankCurrencySymbol($tx, $orderStoreId);

            // =========================================================
            // STEP A: Optional Automatic Two-Stage Hold Confirm
            // =========================================================
            if ($wantAutoConfirm) {
                $txStatus    = strtoupper((string)($tx['status'] ?? ''));
                $txPayType   = strtoupper((string)($tx['pay_type'] ?? 'O'));
                $txAmount = (int)$tx['amount'];
                if ($txPayType === 'T' && $txStatus === 'AUTHORIZED' && $txAmount > 0 && empty($tx['released_amount'])
                    && empty($tx['refunded_amount']) && empty($tx['capture_receipt_review']) && empty($tx['reconcile_required'])) {
                    require_once DIR_SYSTEM . 'library/tbank/TbankReceiptBuilder.php';
                    require_once DIR_SYSTEM . 'library/tbank/TbankRefundItems.php';
                    require_once DIR_SYSTEM . 'library/tbank/TbankHoldCapture.php';
                    $currentOrder = $this->model_checkout_order->getOrder($orderId);
                    if (!$currentOrder || (int)$currentOrder['order_status_id'] !== $confirmTriggerId) {
                        return;
                    }
                    $products = $this->model_extension_payment_tbank->getOrderProducts($orderId);
                    $totals = $this->model_extension_payment_tbank->getOrderTotals($orderId);
                    $vouchers = $this->model_extension_payment_tbank->getOrderVouchers($orderId);
                    $held = json_decode((string)($tx['confirmed_items_json'] ?? ''), true);
                    $document = \TbankRefundItems::document($tx);
                    $source = json_decode((string)$document, true);
                    if (($held['mode'] ?? '') === 'hold') {
                        $matches = hash_equals((string)($held['key'] ?? ''), \TbankRefundItems::orderKey($currentOrder, $products, $totals, $vouchers));
                    } else {
                        // Before order snapshots, a detailed Init receipt and an independently matching current order
                        // total can still prove an unchanged, ordinary full-price basket.
                        $matches = false;
                        $calc = $this->calculatePayableDetails($currentOrder, (string)($tx['payment_channel'] ?? 'card'));
                        if (is_array($source) && in_array($tx['amount_mode'] ?? '', ['full', 'without_shipping'], true)
                            && $calc['amount_mode'] === $tx['amount_mode'] && (int)$calc['final_kop'] === $txAmount) {
                            $builder = $buildReceiptHelper();
                            $original = $builder->prepareOrderBreakdown($products, $totals, $txAmount, $calc['rate_to_bank'],
                                $tx['amount_mode'] === 'without_shipping', (int)($tx['fee_amount'] ?? 0), $vouchers);
                            try {
                                $builder->buildCapturedReceipt($currentOrder, $original, $original, $source);
                                $matches = true;
                            } catch (\RuntimeException $error) {
                                $matches = false;
                            }
                        }
                    }
                    if (!$matches) {
                        $this->model_extension_payment_tbank->addSilentOrderHistory($orderId, $orderStatusId,
                            'Т-Банк: исходный состав холда не подтверждён или заказ изменён. Сверьте позиции и подтвердите списание вручную.');
                        return;
                    }
                    $receipt = null;
                    if ($document !== null && $document !== '') {
                        if (!is_array($source)) {
                            throw new \RuntimeException('Не удалось проверить исходный чек для списания.');
                        }
                        $receipt = $buildReceiptHelper()->fullCaptureReceipt($source, $orderInfo, $txAmount);
                    } elseif ($document === null && $fiscalEnabled) {
                        $this->model_extension_payment_tbank->addSilentOrderHistory($orderId, $orderStatusId,
                            'Т-Банк: состав исходного чека холда неизвестен. Сверьте позиции и подтвердите списание вручную.');
                        return;
                    }
                    $api = $this->createApiClient($orderStoreId, (string)$tx['terminal_key']);
                    $res = \TbankHoldCapture::submit($this->model_extension_payment_tbank, $api, $tx, $txAmount, $receipt, '');

                    if (!empty($res['Success'])) {
                        $tx = $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId);

                        $this->model_extension_payment_tbank->addLog('INFO', 'Confirm:AutoSent', [
                            'trigger_status_id' => $orderStatusId,
                            'amount_kop'        => $txAmount,
                        ], $orderId, $paymentId);
                        $this->model_extension_payment_tbank->addSilentOrderHistory(
                            $orderId,
                            $orderStatusId,
                            'Т-Банк: холд автоматически подтверждён (Confirm, ' . number_format($txAmount / 100, 2, '.', ' ') . ' ' . $orderCurrSym . ' · PaymentId #' . $paymentId . ').'
                        );
                    } else {
                        $errMsg = (string)($res['error'] ?? $res['Message'] ?? $res['Details'] ?? 'Неизвестная ошибка Т-Банка');
                        $this->model_extension_payment_tbank->addLog('ERROR', 'Confirm:AutoFailed', [
                            'trigger_status_id' => $orderStatusId,
                            'error'             => $errMsg,
                            'error_code'        => (string)($res['ErrorCode'] ?? ''),
                        ], $orderId, $paymentId);
                        $this->model_extension_payment_tbank->addSilentOrderHistory(
                            $orderId,
                            $orderStatusId,
                            'Т-Банк: ошибка автоподтверждения холда (' . $errMsg . '). Подтвердите списание вручную во вкладке «Т-Банк».'
                        );
                    }
                }
            }

        } catch (\Throwable $e) {
            try {
                $this->model_extension_payment_tbank->addLog('ERROR', 'OrderHistoryEvent:AutoException', [
                    'error' => $e->getMessage(),
                ], $orderId);
            } catch (\Throwable $ignored) {
                // Never break order status update
            }
        } finally {
            if ($payLockAcquired && $payLockKey !== '') {
                try {
                    $this->model_extension_payment_tbank->releaseAdvisoryLock($payLockKey);
                } catch (\Throwable $ignored) {
                }
            }
            if ($histLockAcquired) {
                try {
                    $this->model_extension_payment_tbank->releaseAdvisoryLock($histLockKey);
                } catch (\Throwable $ignored) {
                }
            }
            unset(self::$closingReceiptInProgress[$orderId]);
            if ($queuedClosing) {
                try {
                    $job = $this->operations()->closingJob($orderId);
                    if ($job) {
                        $this->workClosingJob($job);
                    }
                } catch (\Throwable $ignored) {
                    // Cron will pick up the durable job once the connection is available.
                }
            }
        }
    }

    private function workClosingJob(array $job): void
    {
        $storeId = (int)$job['store_id'];
        require_once DIR_SYSTEM . 'library/tbank/TbankClosingWorker.php';
        $settings = [];
        foreach (['fiscal_enabled', 'closing_receipt_mode', 'marking_enabled', 'email_company',
            'fallback_email', 'normalize_phone_e164'] as $name) {
            $key = 'payment_tbank_' . $name;
            $settings[$key] = $this->getStoreSettingValue($storeId, $key);
        }
        if (empty($settings['payment_tbank_fallback_email'])) {
            $settings['payment_tbank_fallback_email'] = $this->getStoreConfigValue($storeId, 'config_email', '');
        }
        try {
            (new \TbankClosingWorker($this->db))->run($job, $settings, function (string $terminal) use ($storeId) {
                return $this->createApiClient($storeId, $terminal);
            }, [$this->model_extension_payment_tbank, 'addLog']);
        } catch (\Throwable $error) {
            $this->operations()->postponeClosing($job);
            $this->model_extension_payment_tbank->addLog('WARNING', 'CLOSING_JOB_WAITING', [], (int)$job['order_id']);
        }
    }

    private function getSettledCheckoutResult(int $orderId, bool $isRepay): ?array
    {
        $this->model_extension_payment_tbank->ensureClosingReceiptColumn();
        $tx = $this->model_extension_payment_tbank->getPrimaryTransactionByOrderId($orderId);
        $status = (string)($tx['status'] ?? '');
        if (in_array($status, ['REFUNDED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED'], true)) {
            return ['success' => false, 'paid' => false, 'status' => $status,
                'error' => 'По заказу зарегистрирован возврат. Статус можно уточнить в магазине.'];
        }
        if (!in_array($status, ['AUTHORIZED', 'CONFIRMED'], true)) {
            return null;
        }
        if (!empty($tx['reconcile_required']) || !empty($tx['order_sync_progress'])) {
            return ['success' => false, 'paid' => false, 'pending' => true, 'status' => $status,
                'error' => 'Магазин сверяет платёж с банком. Повторно оплачивать заказ не требуется.'];
        }
        return ['success' => true, 'paid' => true,
            'redirect' => str_replace('&amp;', '&', $this->url->link('extension/payment/tbank/success', $isRepay ? self::repayReturnQuery($orderId) : '', true))];
    }

    private const SBP_MIN_KOPEKS = 1000;

    private function getCheckoutChannels(int $storeId, ?int $amount = null): array
    {
        $channels = [];
        foreach (['card', 'sbp_qr', 'tpay'] as $channel) {
            $channels[$channel] = (bool)$this->getStoreSettingValue($storeId, 'payment_tbank_enable_' . $channel, true);
        }
        if ($amount !== null) {
            $channels['sbp_qr'] = $channels['sbp_qr'] && $amount >= self::SBP_MIN_KOPEKS;
            if ($amount <= 0) {
                return array_fill_keys(array_keys($channels), false);
            }
        }
        return $channels;
    }

    private function checkoutChannelNotice(int $storeId, ?int $amount, array $channels): string
    {
        if ($amount !== null && $amount > 0 && $amount < self::SBP_MIN_KOPEKS
            && $this->getStoreSettingValue($storeId, 'payment_tbank_enable_sbp_qr', true)) {
            return in_array(true, $channels, true) ? 'СБП доступна для платежей от 10 ₽.'
                : 'СБП доступна от 10 ₽. Для этого платежа обратитесь в магазин.';
        }
        return !in_array(true, $channels, true) ? 'Оплата через Т-Банк сейчас недоступна.' : '';
    }

    private function checkoutUi(array $channels, string $selected, string $inputName): array
    {
        $dir = DIR_SYSTEM . 'library/tbank/checkout/';
        $methods = [
            'card'   => ['Картой или Mir Pay', 'card.svg', 26, 22],
            'sbp_qr' => ['СБП', 'sbp.svg', 20, 24],
            'tpay'   => ['T-Pay', 'tpay.svg', 48, 20],
        ];
        $options = '';
        foreach (array_keys(array_filter($channels)) as $channel) {
            [$name, $icon, $width, $height] = $methods[$channel];
            $label = '<img alt="" width="' . $width . '" height="' . $height . '" src="data:image/svg+xml;base64,'
                . base64_encode(file_get_contents($dir . $icon)) . '">' . $name;
            $options .= '<label class="tb-option' . ($channel === $selected ? ' is-selected' : '') . '"><input type="radio" name="' . $inputName . '" value="' . $channel
                . '"' . ($channel === $selected ? ' checked' : '') . '>' . $label . '</label>';
        }
        $single = count(array_filter($channels)) === 1;
        return [
            'checkout_methods' => '<fieldset class="tb-methods" data-tb-choice' . ($single ? ' hidden' : '')
                . '><legend>Чем оплатить?</legend><div class="tb-options">' . $options . '</div></fieldset>',
            'checkout_panel' => '<style>' . file_get_contents($dir . 'checkout.css') . '</style>'
                . ($channels['sbp_qr'] ? file_get_contents($dir . 'sbp.html')
                    . '<script>' . file_get_contents($dir . 'sbp.js') . '</script>' : ''),
        ];
    }

    private function initOrderPayment(int $orderId, string $channel, array $options = []): array
    {
        $orderInfo = $this->model_checkout_order->getOrder($orderId);
        if (!$orderInfo) {
            return ['success' => false, 'error' => 'Заказ #' . $orderId . ' не найден.'];
        }

        $orderStoreId = (int)($orderInfo['store_id'] ?? $this->config->get('config_store_id'));
        if ($this->getStoreSettingValue($orderStoreId, 'payment_tbank_secret_key', '') === '') {
            return ['success' => false, 'error' => 'Оплата через Т-Банк временно недоступна. Обратитесь в магазин.'];
        }
        $calc         = $this->calculatePayableDetails($orderInfo, $channel);
        $amountKop    = (int)$calc['final_kop'];
        $rubRate      = (float)$calc['rate_to_bank'];
        if ($amountKop <= 0) {
            if ($rubRate <= 0) {
                $this->model_extension_payment_tbank->addLog('WARNING', 'CHECKOUT_BANK_RATE_MISSING', ['store_id' => $orderStoreId], $orderId);
            }
            return ['success' => false, 'error' => 'Оплата через Т-Банк временно недоступна. Выберите другой способ оплаты или обратитесь в магазин.'];
        }
        $channels = $this->getCheckoutChannels($orderStoreId, $amountKop);
        if (empty($channels[$channel])) {
            $configured = $this->getCheckoutChannels($orderStoreId);
            $message = $channel === 'sbp_qr' && $configured[$channel] && $amountKop < self::SBP_MIN_KOPEKS
                ? 'СБП доступна для платежей от 10 ₽. Выберите другой способ оплаты.'
                : 'Этот способ оплаты недоступен. Выберите другой способ или обратитесь в магазин.';
            return ['success' => false, 'error' => $message];
        }
        if ($this->model_extension_payment_tbank->ensureClosingReceiptColumn() === false) {
            return ['success' => false, 'error' => 'Оплата через Т-Банк временно недоступна. Выберите другой способ оплаты или обратитесь в магазин.'];
        }

        $tbankOrderId = $orderId . '_' . bin2hex(random_bytes(12));

        $configuredPayType = (string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_pay_type', 'O') ?: 'O');
        // SBP (NSPK) does not support two-stage hold (PayType=T) in T-Bank API v2 -> always use single-stage (O)
        $effectivePayType  = ($channel === 'sbp_qr')
            ? 'O'
            : (in_array($configuredPayType, ['O', 'T'], true) ? $configuredPayType : 'O');
        $ttlMins   = max(5, min(43200, (int)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_link_ttl', 60) ?: 60)));
        $expiresAt = time() + $ttlMins * 60;
        $dueDate   = gmdate('Y-m-d\TH:i:s\Z', $expiresAt);

        $formMode = (string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_form_mode', 'redirect') ?: 'redirect');
        $isRepay  = !empty($options['is_repay']);
        $isIframe = ($channel === 'card' && $formMode === 'iframe' && empty($options['force_redirect']));
        $repayParam = $isRepay ? self::repayReturnQuery($orderId) : '';
        $successUrl = str_replace('&amp;', '&', $isIframe
            ? $this->url->link('extension/payment/tbank/iframeReturn', 'status=success' . ($isRepay ? '&' . self::repayReturnQuery($orderId) : ''), true)
            : $this->url->link('extension/payment/tbank/success', $repayParam, true));
        $failUrl = str_replace('&amp;', '&', $isIframe
            ? $this->url->link('extension/payment/tbank/iframeReturn', 'status=fail' . ($isRepay ? '&' . self::repayReturnQuery($orderId) : ''), true)
            : $this->url->link('extension/payment/tbank/fail', $repayParam, true));
        $notificationUrl = str_replace('&amp;', '&', $this->url->link('extension/payment/tbank/webhook', '', true));

        // T-Bank API v2 strict limits: Description <= 140 chars (SBP/saved cards), clean UTF-8 without HTML entities
        $cleanStoreName = html_entity_decode((string)($orderInfo['store_name'] ?? $this->config->get('config_name')), ENT_QUOTES, 'UTF-8');
        $cleanStoreName = trim((string)preg_replace('/\s+/u', ' ', strip_tags($cleanStoreName)));
        $rawDesc        = 'Оплата заказа #' . $orderId . ($cleanStoreName !== '' ? (' в ' . $cleanStoreName) : '');
        $description    = function_exists('mb_substr')
            ? (mb_strlen($rawDesc, 'UTF-8') > 140 ? rtrim(mb_substr($rawDesc, 0, 139, 'UTF-8')) . '…' : $rawDesc)
            : (strlen($rawDesc) > 140 ? substr($rawDesc, 0, 140) : $rawDesc);

        // T-Bank API v2 DATA rules: max 20 pairs, key <= 20 chars, non-empty string value <= 100 chars
        $initData = [
            'CMS'        => 'OpenCart3',
            'Channel'    => substr($channel, 0, 100),
            'AmountMode' => substr((string)$calc['amount_mode'], 0, 100),
            'FeeKop'     => (string)$calc['fee_kop'],
        ];
        $cleanEmail = trim((string)($orderInfo['email'] ?? ''));
        if ($cleanEmail !== '') {
            $initData['Email'] = substr($cleanEmail, 0, 100);
        }
        $cleanPhone = trim((string)($orderInfo['telephone'] ?? ''));
        if ($cleanPhone !== '') {
            $initData['Phone'] = substr($cleanPhone, 0, 100);
        }

        $initParams = [
            'Amount'          => $amountKop,
            'OrderId'         => $tbankOrderId,
            'Description'     => $description,
            'PayType'         => $effectivePayType,
            'Language'        => (string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_language', 'ru') ?: 'ru'),
            'RedirectDueDate' => $dueDate,
            'NotificationURL' => $notificationUrl,
            'SuccessURL'      => $successUrl,
            'FailURL'         => $failUrl,
            'DATA'            => $initData,
        ];

        $customerKey = trim((string)($options['customer_key'] ?? ''));
        if ($customerKey !== '') {
            $initParams['CustomerKey'] = substr($customerKey, 0, 36);
        }
        if ($channel === 'card') {
            $savingCard = !empty($options['save_card']) && $customerKey !== '';
            $initParams['Recurrent'] = $savingCard ? 'Y' : 'N';
            $initParams['DATA']['OperationInitiatorType'] = $savingCard ? '1' : (!empty($options['saved_charge']) ? '2' : '0');
        }

        if ($this->getStoreSettingValue($orderStoreId, 'payment_tbank_fiscal_enabled', false)) {
            require_once DIR_SYSTEM . 'library/tbank/TbankReceiptBuilder.php';
            $products = $this->model_extension_payment_tbank->getOrderProducts($orderId);
            $totals   = $this->model_extension_payment_tbank->getOrderTotals($orderId);
            $vouchers = $this->model_extension_payment_tbank->getOrderVouchers($orderId);

            $taxClassMap = $this->getStoreSettingValue($orderStoreId, 'payment_tbank_tax_class_map', []);
            $sendBasketVal = $this->hasStoreSetting($orderStoreId, 'payment_tbank_send_basket_items')
                ? (bool)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_send_basket_items', false)
                : true;
            $normPhoneVal = $this->hasStoreSetting($orderStoreId, 'payment_tbank_normalize_phone_e164')
                ? (bool)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_normalize_phone_e164', false)
                : true;

            $storeConfigEmail = trim((string)$this->getStoreConfigValue($orderStoreId, 'config_email', ''));
            $builder = new TbankReceiptBuilder([
                'ffd_version'           => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_ffd_version', '1.2') ?: '1.2',
                'taxation'              => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_taxation', 'usn_income') ?: 'usn_income',
                'vat_mode'              => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_vat_mode', 'single') ?: 'single',
                'default_vat'           => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_default_vat', 'vat105') ?: 'vat105',
                'shipping_vat'          => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_shipping_vat', 'vat105') ?: 'vat105',
                'tax_class_map'         => is_array($taxClassMap) ? $taxClassMap : [],
                'payment_method'        => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_payment_method', 'full_prepayment') ?: 'full_prepayment',
                'payment_object'        => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_payment_object', 'commodity') ?: 'commodity',
                'measurement_unit'      => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_measurement_unit', 'шт') ?: 'шт',
                'item_name_mode'        => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_receipt_item_name_mode', 'name_options') ?: 'name_options',
                'email_company'         => trim((string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_email_company', '') ?: $storeConfigEmail)),
                'fallback_email'        => $this->getStoreSettingValue($orderStoreId, 'payment_tbank_fallback_email', '') ?: $storeConfigEmail,
                'send_basket_items'     => $sendBasketVal,
                'order_summary_name'    => (string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_order_summary_name', '') ?: 'Оплата заказа №{order_id}'),
                'shipping_receipt_name' => (string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_shipping_receipt_name', '') ?: ''),
                'normalize_phone_e164'  => $normPhoneVal,
            ]);

            $excludeShipping = ((string)$calc['amount_mode'] === 'without_shipping');
            $configuredPm = (string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_payment_method', 'full_prepayment') ?: 'full_prepayment');
            $overrideReceiptMethod = (
                in_array((string)$calc['amount_mode'], ['percent', 'fixed'], true)
                && (int)$calc['base_kop'] < (int)$calc['full_kop']
                && $configuredPm === 'full_prepayment'
            ) ? 'prepayment' : null;
            try {
                $initParams['Receipt'] = $builder->build($orderInfo, $products, $totals, $amountKop, $rubRate, $overrideReceiptMethod, false, (int)$calc['fee_kop'], $excludeShipping, [], $vouchers);
            } catch (\RuntimeException $receiptErr) {
                $this->model_extension_payment_tbank->addLog('ERROR', 'RECEIPT_TOTAL_MISMATCH', [
                    'order_id'   => $orderId,
                    'amount_kop' => $amountKop,
                    'error'      => $receiptErr->getMessage(),
                ], $orderId);
                return [
                    'success' => false,
                    'error'   => $receiptErr->getMessage(),
                ];
            }
        }

        $terminal = trim((string)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_terminal_key', ''));
        $markingEnabled = (bool)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_marking_enabled', false);
        if ($markingEnabled && empty($initParams['Receipt'])) {
            $this->model_extension_payment_tbank->addLog('WARNING', 'CHECKOUT_MARKING_NOT_READY', [
                'store_id' => $orderStoreId, 'reason' => 'Для продажи маркированных товаров включите фискализацию.',
            ], $orderId);
            return ['success' => false, 'error' => 'Оплата через Т-Банк временно недоступна. Выберите другой способ оплаты или обратитесь в магазин.'];
        }
        $partialPrepayment = in_array($calc['amount_mode'], ['percent', 'fixed'], true) && $calc['base_kop'] < $calc['full_kop'];
        require_once DIR_SYSTEM . 'library/tbank/TbankReceiptBuilder.php';
        $markRules = null;
        $markGtins = [];
        $gtinRequired = false;
        if ($markingEnabled) {
            try {
                require_once DIR_SYSTEM . 'library/tbank/TbankMarkingPolicy.php';
                $profile = \TbankMarkingPolicy::local($this->db, $orderStoreId, 'payment_tbank_mark_profile', false);
                $markRules = \TbankMarkingPolicy::classify($this->db, $products, $profile);
                require_once DIR_SYSTEM . 'library/tbank/TbankCatalogGtins.php';
                $gtinRequired = !empty($profile['gtin_required']);
                $identities = \TbankCatalogGtins::forOrder($this->db, $products);
                foreach ($markRules as $line => $rule) {
                    $identity = \TbankCatalogGtins::identity($identities, (int)$line, $gtinRequired && $rule === 'required');
                    if (!empty($identity['gtin'])) {
                        $markGtins[$line] = $identity['gtin'];
                    }
                    if ($rule === 'required' && !empty($identity['problem'])) {
                        throw new \RuntimeException($identity['problem']);
                    }
                }
                if (array_diff($markRules, ['plain'])) {
                    if (($profile['mode'] ?? 'scan') === 'scan' && !empty($profile['cipher'])) {
                        $profile['password'] = \TbankMarkingCredentials::open($profile['cipher'], $orderStoreId);
                    }
                    $registration = \TbankMarkingPolicy::registration($orderStoreId, $terminal,
                        (string)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_environment', ''));
                    $closingMode = $this->getStoreSettingValue($orderStoreId, 'payment_tbank_closing_receipt_mode',
                        $this->getStoreSettingValue($orderStoreId, 'payment_tbank_auto_closing_receipt', false) ? 'manual' : 'disabled');
                    $readiness = \TbankMarkingPolicy::readiness($profile, $registration, $initParams['Receipt']['FfdVersion'], $sendBasketVal, $configuredPm, $closingMode);
                    if ($readiness) {
                        throw new \RuntimeException(implode(' ', $readiness));
                    }
                    if (in_array('unknown', $markRules, true)) {
                        throw new \RuntimeException('Для позиций заказа не определён признак маркировки.');
                    }
                    $original = $builder->prepareOrderBreakdown($products, $totals, $amountKop, $rubRate,
                        $excludeShipping, (int)$calc['fee_kop'], $vouchers);
                    $builder->previewClosingRows($orderInfo, $original, $initParams['Receipt'], $markRules);
                }
            } catch (\RuntimeException $error) {
                $this->model_extension_payment_tbank->addLog('WARNING', 'CHECKOUT_MARKING_NOT_READY', [
                    'store_id' => $orderStoreId, 'reason' => $error->getMessage(),
                ], $orderId);
                $limit = $error->getMessage() === TbankReceiptBuilder::ITEMS_LIMIT_MESSAGE;
                return ['success' => false, 'error' => $limit
                    ? 'Заказ не помещается в один кассовый чек. Уменьшите количество товаров или разделите покупку на несколько заказов.'
                    : 'Оплата через Т-Банк временно недоступна. Выберите другой способ оплаты или обратитесь в магазин.'];
            }
        }
        $fiscalSnapshot = TbankReceiptBuilder::snapshotForClosing($initParams['Receipt'] ?? null, $partialPrepayment, $markRules, $markGtins, $gtinRequired);

        $api = $this->createApiClient($orderStoreId, $terminal);
        $holdJson = null;
        if ($effectivePayType === 'T') {
            require_once DIR_SYSTEM . 'library/tbank/TbankRefundItems.php';
            require_once DIR_SYSTEM . 'library/tbank/TbankReceiptBuilder.php';
            $products = $products ?? $this->model_extension_payment_tbank->getOrderProducts($orderId);
            $totals = $totals ?? $this->model_extension_payment_tbank->getOrderTotals($orderId);
            $vouchers = $vouchers ?? $this->model_extension_payment_tbank->getOrderVouchers($orderId);
            $holdBuilder = $builder ?? new TbankReceiptBuilder([]);
            $holdKey = \TbankRefundItems::orderKey($orderInfo, $products, $totals, $vouchers);
            $basket = $holdBuilder->prepareOrderBreakdown($products, $totals, $amountKop, $rubRate,
                $calc['amount_mode'] === 'without_shipping', (int)$calc['fee_kop'], $vouchers);
            $holdJson = json_encode(['mode' => 'hold', 'key' => $holdKey, 'breakdown' => $basket], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($holdJson === false) {
                throw new \RuntimeException('Не удалось сохранить состав заказа для холдирования.');
            }
        }
        $identity = $initParams;
        unset($identity['OrderId'], $identity['RedirectDueDate']);
        if ($markRules !== null) {
            $identity['marking_rules'] = $markRules;
            $identity['marking_gtins'] = $markGtins;
            $identity['marking_gtin_required'] = $gtinRequired;
        }
        $savedCharge = !empty($options['saved_charge']);
        if ($holdJson !== null) {
            $identity['hold_order_key'] = $holdKey;
        }
        $fingerprint = hash('sha256', serialize([$terminal, $identity, $savedCharge]));
        $open = $this->model_extension_payment_tbank->getOpenCheckoutAttempts($orderId);
        if ($open) {
            $previous = $open[0];
            $previousId = (string)$previous['payment_id'];
            $bankAllowsForm = true;
            // Only a definitive bank result can release an older attempt, including pre-upgrade rows.
            if (count($open) === 1 && in_array($previous['status'], ['NEW', 'FORM_SHOWED'], true)) {
                $state = $this->getStateForPayment($orderStoreId, $previous, $previousId);
                if (!empty($state['Success']) && (string)($state['PaymentId'] ?? '') === $previousId
                    && (string)($state['OrderId'] ?? '') === (string)$previous['tbank_order_id']
                    && (string)($state['TerminalKey'] ?? '') === (string)$previous['terminal_key'] && !empty($state['Status'])) {
                    $bankStatus = (string)$state['Status'];
                    $bankAllowsForm = in_array($bankStatus, ['NEW', 'FORM_SHOWED'], true);
                    if ($bankStatus !== $previous['status']) {
                        $this->applyGatewayStatusUpdate($previous, $bankStatus, TbankApi::extractGatewayAmountKop($state), 'Т-Банк: проверка предыдущей оплаты');
                    }
                }
            }
            $open = $this->model_extension_payment_tbank->getOpenCheckoutAttempts($orderId);
            if ($open) {
                $previous = $open[0];
                $previousId = (string)$previous['payment_id'];
                $remaining = (int)$previous['checkout_expires_at'] - time();
                $sameForm = count($open) === 1 && $bankAllowsForm && !$savedCharge && $remaining > 0
                    && empty($previous['reconcile_required']) && empty($previous['order_sync_progress'])
                    && in_array($previous['status'], ['NEW', 'FORM_SHOWED'], true)
                    && $previous['payment_channel'] === $channel
                    && hash_equals((string)$previous['checkout_fingerprint'], $fingerprint);
                if ($sameForm) {
                    return $this->checkoutResponse($api, $orderStoreId, $channel, $previousId, $amountKop, (string)$previous['payment_url'], $remaining);
                }

                $settled = $this->getSettledCheckoutResult($orderId, $isRepay);
                if ($settled !== null) {
                    return $settled;
                }
                return ['success' => false, 'pending' => true, 'payment_id' => $previousId,
                    'error' => 'По заказу уже открыта оплата. Завершите её по первоначальной ссылке или дождитесь окончания её срока, чтобы выбрать другой способ.'];
            }
        }

        $snapshot = [
            'order_id'        => $orderId,
            'tbank_order_id'  => $tbankOrderId,
            'terminal_key'    => $terminal,
            'pay_type'        => $effectivePayType,
            'payment_channel' => $channel,
            'amount'          => $amountKop,
            'fee_amount'      => (int)$calc['fee_kop'],
            'amount_mode'     => (string)$calc['amount_mode'],
            'confirmed_items_json' => $holdJson,
            'fiscal_receipt_json'  => $fiscalSnapshot,
            'sale_refund_receipt'  => TbankReceiptBuilder::refundSnapshot($initParams['Receipt'] ?? null),
            'pricing_json' => json_encode(['currency' => $calc['bank_currency'], 'rate' => $rubRate, 'amount' => $amountKop]),
            'checkout_fingerprint' => $fingerprint,
            'checkout_expires_at'  => $expiresAt,
        ];


        require_once DIR_SYSTEM . 'library/tbank/TbankInitRecovery.php';
        $operations = $this->operations();
        $intent = ['order_id' => $orderId, 'reference' => $tbankOrderId];
        try {
            if (!$operations->reserveInit($orderId, $orderStoreId, $snapshot)) {
                return $this->initAwaitingLookup();
            }
            $res = $api->init($initParams);
            if (\TbankInitRecovery::definitiveRejection($res)) {
                $operations->finishInit($intent);
                return ['success' => false, 'error' => 'Банк отклонил создание платежа. Повторите попытку или обратитесь в магазин.'];
            }
            $paymentId = (string)($res['PaymentId'] ?? '');
            if (($res['Success'] ?? null) !== true || !preg_match('/^[0-9]{1,32}$/D', $paymentId)
                || (string)($res['TerminalKey'] ?? $terminal) !== $terminal
                || (string)($res['OrderId'] ?? $tbankOrderId) !== $tbankOrderId
                || (isset($res['Amount']) && TbankApi::extractGatewayAmountKop($res) !== $amountKop)) {
                return $this->initAwaitingLookup();
            }
            $paymentUrl = (string)($res['PaymentURL'] ?? '');
            $this->model_extension_payment_tbank->createTransaction($snapshot + [
                'payment_id' => $paymentId, 'status' => 'NEW', 'payment_url' => $paymentUrl,
            ]);
            if (!self::isSafeHttpsUrl($paymentUrl) && $channel !== 'sbp_qr') {
                return $this->initAwaitingLookup();
            }
            $operations->finishInit($intent);
        } catch (\Throwable $error) {
            $this->model_extension_payment_tbank->addLog('WARNING', 'INIT_RECOVERY_REQUIRED', [], $orderId);
            return $this->initAwaitingLookup();
        }

        if ((int)$orderInfo['order_status_id'] === 0) {
            $newStatusId = (int)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_order_status_new', 1) ?: 1;
            $this->model_checkout_order->addOrderHistory($orderId, $newStatusId, 'Создан платёж Т-Банк #' . $paymentId, false);
        }

        return $this->checkoutResponse($api, $orderStoreId, $channel, $paymentId, $amountKop, $paymentUrl, $ttlMins * 60, true);
    }

    private function operations(): \TbankOperations
    {
        require_once DIR_SYSTEM . 'library/tbank/TbankOperations.php';
        return new \TbankOperations($this->db);
    }

    private function initAwaitingLookup(): array
    {
        return ['success' => false, 'pending' => true,
            'error' => 'Уточняем результат создания платежа в банке. Проверьте снова через минуту.'];
    }

    /** Called under the order payment lock, before a new Init or reuse of a known transaction. */
    private function reconcileCheckoutIntent(int $orderId, int $storeId): bool
    {
        $operations = $this->operations();
        $intent = $operations->pendingInit($orderId);
        if (!$intent) {
            return true;
        }
        if ((int)$intent['store_id'] !== $storeId || (int)$intent['check_after'] > time()) {
            return false;
        }
        $operations->postponeInit($intent);
        require_once DIR_SYSTEM . 'library/tbank/TbankInitRecovery.php';
        $snapshot = \TbankInitRecovery::snapshot($intent);
        if (!$snapshot) {
            return false;
        }
        try {
            $api = $this->createApiClient($storeId, $snapshot['terminal_key']);
            $resolution = \TbankInitRecovery::lookup($api, $intent, $snapshot);
            if ($resolution['state'] === 'absent') {
                $operations->finishInit($intent);
                return true;
            }
            if ($resolution['state'] !== 'found') {
                return false;
            }

            $paymentId = $resolution['payment_id'];
            $this->model_extension_payment_tbank->createTransaction(\TbankInitRecovery::transaction($resolution, $snapshot));
            $tx = $this->model_extension_payment_tbank->getTransactionByPaymentId($paymentId);
            if (!$tx) {
                return false;
            }
            if ($resolution['status'] !== 'NEW') {
                $this->applyGatewayStatusUpdate($tx, $resolution['status'], $resolution['amount'], 'Т-Банк: восстановление Init');
            }
            if (!\TbankInitRecovery::canResume($resolution, $snapshot)
                && !$this->cancelUnshownPayment($api, $paymentId)) {
                return false;
            }
            $operations->finishInit($intent);
            return true;
        } catch (\Throwable $error) {
            $this->model_extension_payment_tbank->addLog('WARNING', 'INIT_RECOVERY_FAILED', [], $orderId);
            return false;
        }
    }

    private function checkoutResponse(TbankApi $api, int $orderStoreId, string $channel, string $paymentId, int $amountKop, string $paymentUrl, int $ttlSeconds, bool $firstPresentation = false): array
    {
        $response = [
            'success'     => true,
            'channel'     => $channel,
            'payment_id'  => $paymentId,
            'amount_kop'  => $amountKop,
            'ttl_seconds' => $ttlSeconds,
            'payment_url' => self::isSafeHttpsUrl($paymentUrl) ? $paymentUrl : '',
        ];

        // SBP QR: sanitize SVG and return as safe data URI for <img> rendering (prevents SVG script XSS)
        // Always fetch PAYLOAD independently so mobile bank link works even if SVG fails.
        if ($channel === 'sbp_qr') {
            $qr = $api->getQr($paymentId, 'IMAGE');
            if (!empty($qr['Success']) && !empty($qr['Data']) && is_string($qr['Data'])) {
                $cleanSvg = self::sanitizeSvg((string)$qr['Data']);
                if ($cleanSvg !== '') {
                    $response['qr_img_src'] = 'data:image/svg+xml;base64,' . base64_encode($cleanSvg);
                }
            }
            $qrPayload = $api->getQr($paymentId, 'PAYLOAD');
            if (!empty($qrPayload['Success']) && !empty($qrPayload['Data']) && self::isSafeHttpsUrl((string)$qrPayload['Data'])) {
                $response['qr_payload'] = (string)$qrPayload['Data'];
            }
        }

        if ($channel === 'sbp_qr') {
            if (empty($response['qr_img_src']) && empty($response['qr_payload'])) {
                $canceled = $firstPresentation && $this->cancelUnshownPayment($api, $paymentId);
                return ['success' => false, 'pending' => !$canceled, 'payment_id' => $paymentId, 'error' => $canceled
                    ? 'Банк не выдал QR-код. Попробуйте ещё раз или выберите другой способ оплаты.'
                    : 'Банк пока не выдал QR-код. Повторите проверку СБП позже.'];
            }
            // The buyer selected SBP. Never redirect a failed QR request to an unrelated bank form.
            unset($response['payment_url']);
        }

        // T-Pay direct link: dynamically check terminal T-Pay status & version (1.0 / 2.0) per T-Bank API v2 docs
        if ($channel === 'tpay') {
            $tpayVersion = $this->resolveTinkoffPayVersion($api, $orderStoreId);
            if ($tpayVersion !== null) {
                $tpayLink = $api->getTinkoffPayLink($paymentId, $tpayVersion);
                if (!empty($tpayLink['Success']) && !empty($tpayLink['Params']['RedirectUrl']) && self::isSafeHttpsUrl((string)$tpayLink['Params']['RedirectUrl'])) {
                    $response['payment_url'] = (string)$tpayLink['Params']['RedirectUrl'];
                }
            }
        }

        return $response;
    }

    /** Cancel only a payment whose link and QR were never shown to the customer. */
    private function cancelUnshownPayment(TbankApi $api, string $paymentId): bool
    {
        $model = $this->model_extension_payment_tbank;
        $lock = 'tbank_wh_' . substr($paymentId, 0, 32);
        if (!$model->acquireAdvisoryLock($lock, 0)) {
            return false;
        }
        try {
            $tx = $model->getTransactionByPaymentId($paymentId);
            if (!$tx || $tx['status'] !== 'NEW' || !empty($tx['reconcile_required'])) {
                return false;
            }
            $state = $api->getState($paymentId);
            if (($state['Success'] ?? null) !== true || (string)($state['TerminalKey'] ?? '') !== $tx['terminal_key']
                || (string)($state['OrderId'] ?? '') !== $tx['tbank_order_id'] || (string)($state['PaymentId'] ?? '') !== $paymentId) {
                return false;
            }
            if (($state['Status'] ?? '') === 'NEW') {
                $reply = $api->cancel($paymentId);
                if (($reply['Success'] ?? null) !== true || (string)($reply['PaymentId'] ?? '') !== $paymentId
                    || ($reply['Status'] ?? '') !== 'CANCELED') {
                    return false;
                }
                $state = $reply;
            }
            $status = (string)($state['Status'] ?? '');
            if (!in_array($status, ['CANCELED', 'DEADLINE_EXPIRED', 'REJECTED'], true)) {
                return false;
            }
            $model->updateTransaction($paymentId, ['status' => $status, 'order_sync_status' => $status]);
            return true;
        } catch (\Throwable $error) {
            $model->addLog('WARNING', 'UNSHOWN_PAYMENT_CANCEL_UNCERTAIN', [], null, $paymentId);
            return false;
        } finally {
            $model->releaseAdvisoryLock($lock);
        }
    }

    /**
     * Queries /v2/TinkoffPay/terminals/{TerminalKey}/status with 15-minute session caching
     * to obtain the exact terminal T-Pay version ("1.0" or "2.0") and verify Allowed=true.
     */
    private function resolveTinkoffPayVersion(TbankApi $api, ?int $storeId = null): ?string
    {
        $terminalKey = trim((string)$this->getStoreSettingValue($storeId ?? (int)$this->config->get('config_store_id'), 'payment_tbank_terminal_key', ''));
        $cacheKey    = 'tbank_tpay_status_' . md5($terminalKey);
        $cached      = $this->session->data[$cacheKey] ?? null;
        if (is_array($cached) && !empty($cached['expires']) && (int)$cached['expires'] > time()) {
            return !empty($cached['allowed']) ? (string)$cached['version'] : null;
        }

        $statusRes = $api->getTinkoffPayStatus();
        $allowed   = !empty($statusRes['Success']) && !empty($statusRes['Params']['Allowed']);
        $version   = trim((string)($statusRes['Params']['Version'] ?? ''));
        if ($version === '' || !preg_match('/^[0-9]+\.[0-9]+$/', $version)) {
            $version = '2.0';
        }

        if (!empty($statusRes['Success']) && isset($statusRes['Params']) && is_array($statusRes['Params'])) {
            $this->session->data[$cacheKey] = [
                'allowed' => $allowed,
                'version' => $version,
                'expires' => time() + 900,
            ];
            return $allowed ? $version : null;
        }

        // Graceful fallback if status probe temporarily failed
        return '2.0';
    }

    private function buildCustomerKey(int $customerId, ?int $storeId = null): string
    {
        $secret = trim((string)$this->getStoreSettingValue($storeId ?? (int)$this->config->get('config_store_id'), 'payment_tbank_secret_key', ''));
        return 'oc3_' . substr(hash_hmac('sha256', 'cust|' . $customerId, $secret !== '' ? $secret : 'tbank'), 0, 28);
    }

    private function maybeSaveCustomerCard(int $orderId, array $payload, ?int $storeId = null): void
    {
        try {
            $orderInfo  = $this->model_checkout_order->getOrder($orderId);
            $customerId = (int)($orderInfo['customer_id'] ?? 0);
            if ($customerId <= 0) {
                return;
            }
            $rebillId = trim((string)($payload['RebillId'] ?? ''));
            $pan      = trim((string)($payload['Pan'] ?? ''));
            $cardId   = trim((string)($payload['CardId'] ?? $rebillId));
            $expDate  = trim((string)($payload['ExpDate'] ?? ''));
            if ($rebillId === '' || $pan === '') {
                return;
            }
            $cardStoreId    = ($storeId !== null) ? $storeId : (int)($orderInfo['store_id'] ?? $this->config->get('config_store_id'));
            $fallbackTerm   = trim((string)$this->getStoreSettingValue($cardStoreId, 'payment_tbank_terminal_key', ''));
            $activeTerminal = trim((string)($payload['TerminalKey'] ?? $fallbackTerm));
            $this->model_extension_payment_tbank->ensureSavedCardsTable();
            $this->model_extension_payment_tbank->saveCustomerCard([
                'customer_id'   => $customerId,
                'terminal_key'  => substr($activeTerminal, 0, 64),
                'customer_key'  => $this->buildCustomerKey($customerId, $cardStoreId),
                'tbank_card_id' => substr($cardId, 0, 64),
                'rebill_id'     => substr($rebillId, 0, 64),
                'pan'           => substr($pan, 0, 32),
                'exp_date'      => substr($expDate, 0, 8),
            ]);
        } catch (\Throwable $e) {
            // Never break webhook OK response if card persistence fails
        }
    }

    private static function detectCardBrand(string $pan): string
    {
        $digits = preg_replace('/[^0-9]/', '', $pan);
        if (preg_match('/^220[0-4]/', (string)$digits)) {
            return 'МИР';
        }
        if (preg_match('/^4/', (string)$digits)) {
            return 'Visa';
        }
        if (preg_match('/^(5[1-5]|222[1-9]|22[3-9][0-9]|2[3-6][0-9]{2}|27[01][0-9]|2720)/', (string)$digits)) {
            return 'Mastercard';
        }
        return 'Карта';
    }

    private static function formatMaskedPan(string $pan): string
    {
        $digits = preg_replace('/[^0-9]/', '', $pan);
        if (strlen((string)$digits) >= 4) {
            return '•••• ' . substr((string)$digits, -4);
        }
        return trim($pan) !== '' ? trim($pan) : '••••';
    }

    private static function formatExpDate(string $exp): string
    {
        $clean = preg_replace('/[^0-9]/', '', $exp);
        if (strlen((string)$clean) === 4) {
            return substr((string)$clean, 0, 2) . '/' . substr((string)$clean, 2, 2);
        }
        return $exp;
    }

    private static function isCardExpired(string $expDate): bool
    {
        $clean = preg_replace('/[^0-9]/', '', $expDate);
        if (strlen((string)$clean) !== 4) {
            return false;
        }
        $month = (int)substr((string)$clean, 0, 2);
        $year  = 2000 + (int)substr((string)$clean, 2, 2);
        if ($month < 1 || $month > 12) {
            return false;
        }
        $curYear  = (int)date('Y');
        $curMonth = (int)date('n');
        return ($year < $curYear) || ($year === $curYear && $month < $curMonth);
    }

    private static function isSafeHttpsUrl(string $url): bool
    {
        $trimmed = trim($url);
        return (bool)preg_match('#^https://[a-z0-9.-]+(/|$)#i', $trimmed);
    }

    private static function sanitizeSvg(string $svg): string
    {
        if (stripos($svg, '<svg') === false) {
            return '';
        }
        $clean = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $svg);
        $clean = preg_replace('#<foreignObject\b[^>]*>.*?</foreignObject>#is', '', (string)$clean);
        $clean = preg_replace('/\bon[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', (string)$clean);
        $clean = preg_replace('/javascript:/i', '', (string)$clean);
        return trim((string)$clean);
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

        // Seamless backward compatibility when upgrading from <= v3.7.0 before clicking Save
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

    private function evaluateOrderPayAccess(array $orderInfo, ?array $tx, int $storeId = 0): array
    {
        $orderId          = (int)($orderInfo['order_id'] ?? 0);
        $effectiveStoreId = ($storeId > 0) ? $storeId : (int)($orderInfo['store_id'] ?? 0);
        if (!$this->getStoreSettingValue($effectiveStoreId, 'payment_tbank_status', false)) {
            return [
                'allowed' => false,
                'reason'  => 'module_disabled',
                'title'   => 'Оплата недоступна',
                'message' => 'Модуль оплаты Т-Банк временно отключён.',
            ];
        }
        if (($orderInfo['payment_code'] ?? '') !== 'tbank') {
            return [
                'allowed' => false,
                'reason'  => 'wrong_payment_code',
                'title'   => 'Другой способ оплаты',
                'message' => 'Для заказа #' . $orderId . ' выбран другой способ оплаты.',
            ];
        }

        $txStatus = strtoupper((string)($tx['status'] ?? ''));
        $hasPaid  = in_array($txStatus, ['AUTHORIZED', 'CONFIRMED', 'PARTIAL_REFUNDED', 'PARTIAL_REVERSED', 'REFUNDED'], true)
            || $this->model_extension_payment_tbank->hasPaidTransaction($orderId);
        if ($hasPaid) {
            return [
                'allowed' => false,
                'reason'  => 'already_paid',
                'title'   => 'Заказ уже оплачен',
                'message' => 'Оплата по заказу #' . $orderId . ' уже получена. Повторная оплата не требуется.',
            ];
        }

        // Block any repeat payment / saved-card retry while an earlier attempt is still under bank/operator reconciliation
        $blockingTx = $this->model_extension_payment_tbank->getBlockingUnsettledTransaction($orderId);
        if ($blockingTx !== null) {
            return [
                'allowed'            => false,
                'reason'             => 'reconcile_pending',
                'reconcile_required' => true,
                'payment_id'         => (string)($blockingTx['payment_id'] ?? ''),
                'title'              => 'Оплата проверяется банком',
                'message'            => 'Предыдущая попытка оплаты по заказу #' . $orderId . ' ожидает подтверждения или сверки с банком. Не повторяйте оплату — дождитесь завершения проверки.',
            ];
        }

        $allowedIds = $this->getAllowedPayStatusIds($effectiveStoreId);
        $curStatus  = (int)($orderInfo['order_status_id'] ?? 0);
        if ($curStatus <= 0) {
            return [
                'allowed' => false,
                'reason'  => 'status_not_allowed',
                'title'   => 'Заказ ещё не подтверждён',
                'message' => 'Заказ #' . $orderId . ' ещё не завершён. Оформите заказ заново или обратитесь к менеджеру магазина.',
            ];
        }
        if (!empty($allowedIds) && !in_array($curStatus, $allowedIds, true)) {
            return [
                'allowed' => false,
                'reason'  => 'status_not_allowed',
                'title'   => 'Заказ проверяется менеджером',
                'message' => 'Заказ #' . $orderId . ' сейчас проверяется менеджером. Ссылка и кнопка оплаты в личном кабинете активируются сразу после подтверждения заказа.',
            ];
        }

        return [
            'allowed' => true,
            'reason'  => 'allowed',
            'title'   => '',
            'message' => '',
        ];
    }

    private function rememberRepayOrder(int $orderId): void
    {
        $orders = $this->session->data['tbank_repay_orders'] ?? [];
        unset($orders[$orderId]);
        $orders[$orderId] = time() + 31 * 86400;
        $this->session->data['tbank_repay_orders'] = array_slice(array_filter($orders, static function ($until): bool {
            return $until >= time();
        }), -20, null, true);
        $this->session->data['tbank_repay_order_id'] = $orderId; // Returns from forms issued before the upgrade.
    }

    private function repayContextOrder(): int
    {
        if (!isset($this->request->get['order_id'])) {
            return (int)($this->session->data['tbank_repay_order_id'] ?? 0);
        }
        $orderId = (int)$this->request->get['order_id'];
        return ($this->session->data['tbank_repay_orders'][$orderId] ?? 0) >= time() ? $orderId : 0;
    }

    private function verifyPayLink(array $order, int $storeId, string $signature): bool
    {
        if ($this->model_extension_payment_tbank->ensureClosingReceiptColumn() === false) {
            return false;
        }
        require_once DIR_SYSTEM . 'library/tbank/TbankPayLinks.php';
        $links = new \TbankPayLinks($this->db);
        $legacy = strpos($signature, 'v2.') === 0 ? [] : $this->storeSettings()->legacyLinkKeys($storeId);
        return $links->verify($order, $storeId, $signature, $legacy);
    }

    private static function repayReturnQuery(int $orderId): string
    {
        return 'repay=1&order_id=' . $orderId;
    }

    private function buildSignedPayUrl(array $orderInfo, int $storeId = 0): string
    {
        $orderId          = (int)($orderInfo['order_id'] ?? 0);
        $effectiveStoreId = ($storeId > 0) ? $storeId : (int)($orderInfo['store_id'] ?? 0);
        $secret           = trim((string)$this->getStoreSettingValue($effectiveStoreId, 'payment_tbank_secret_key', ''));
        if ($orderId <= 0 || $secret === '') {
            return '';
        }
        if ($this->model_extension_payment_tbank->ensureClosingReceiptColumn() === false) {
            return '';
        }
        require_once DIR_SYSTEM . 'library/tbank/TbankPayLinks.php';
        $sig = (new \TbankPayLinks($this->db))->sign($orderInfo, $effectiveStoreId);
        if ($effectiveStoreId > 0 && !empty($orderInfo['store_url'])) {
            $base = trim((string)$orderInfo['store_url']);
            if (defined('HTTPS_SERVER') && HTTPS_SERVER && stripos($base, 'http://') === 0) {
                $base = 'https://' . substr($base, 7);
            }
            return rtrim($base, '/') . '/index.php?route=extension/payment/tbank/repay&order_id=' . $orderId . '&sig=' . $sig;
        }
        return str_replace('&amp;', '&', $this->url->link('extension/payment/tbank/repay', 'order_id=' . $orderId . '&sig=' . $sig, true));
    }

    private function maybeAutoEmailPayLink(array $orderInfo, int $orderStatusId, ?array $tx, int $storeId = 0): void
    {
        $orderId          = (int)($orderInfo['order_id'] ?? 0);
        $effectiveStoreId = ($storeId > 0) ? $storeId : (int)($orderInfo['store_id'] ?? 0);
        if ($orderId <= 0) {
            return;
        }
        if ($this->model_extension_payment_tbank->hasPayLinkEmailBeenSent($orderId)) {
            return;
        }
        $access = $this->evaluateOrderPayAccess($orderInfo, $tx, $effectiveStoreId);
        if (!$access['allowed']) {
            return;
        }

        $toEmail = trim((string)($orderInfo['email'] ?? ''));
        if ($toEmail === '' || filter_var($toEmail, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }

        $payUrl = $this->buildSignedPayUrl($orderInfo, $effectiveStoreId);
        if ($payUrl === '') {
            return;
        }

        $storeName = html_entity_decode((string)(($orderInfo['store_name'] ?? '') !== '' ? $orderInfo['store_name'] : $this->config->get('config_name')), ENT_QUOTES, 'UTF-8');
        $customerName = trim((string)($orderInfo['firstname'] ?? '') . ' ' . (string)($orderInfo['lastname'] ?? ''));
        if ($customerName === '') {
            $customerName = 'Покупатель';
        }
        $currencyCode  = (string)($orderInfo['currency_code'] ?? $this->config->get('config_currency'));
        $currencyValue = (float)($orderInfo['currency_value'] ?? 1.0);
        $totalFormatted = $this->currency->format((float)$orderInfo['total'], $currencyCode, $currencyValue);

        $subjectTpl = trim((string)$this->getStoreSettingValue($effectiveStoreId, 'payment_tbank_pay_link_subject', ''));
        if ($subjectTpl === '') {
            $subjectTpl = 'Заказ №{order_id} подтверждён — ссылка на оплату ({store_name})';
        }
        $bodyTpl = trim((string)$this->getStoreSettingValue($effectiveStoreId, 'payment_tbank_pay_link_body', ''));
        if ($bodyTpl === '') {
            $bodyTpl = "Здравствуйте, {customer_name}!\n\nВаш заказ №{order_id} на сумму {total} подтверждён и готов к оплате.\nПерейдите по защищённой ссылке, чтобы оплатить заказ банковской картой, через СБП или T-Pay:\n{pay_url}\n\nС уважением, команда {store_name}.";
        }

        $replace = [
            '{order_id}'      => (string)$orderId,
            '{customer_name}' => $customerName,
            '{total}'         => $totalFormatted,
            '{pay_url}'       => $payUrl,
            '{store_name}'    => $storeName,
        ];
        $subject = trim(preg_replace('/[\r\n]+/', ' ', strtr($subjectTpl, $replace)));
        $body    = trim(strtr($bodyTpl, $replace));

        if ($this->sendPayLinkEmail($toEmail, $subject, $body, $payUrl, $storeName, $effectiveStoreId)) {
            $this->model_extension_payment_tbank->recordPayLinkEmailSent($orderId, $toEmail, 'auto_status');
            $this->model_extension_payment_tbank->addSilentOrderHistory(
                $orderId,
                $orderStatusId,
                'Т-Банк: клиенту автоматически отправлена ссылка на оплату на ' . $toEmail . '.'
            );
        }
    }

    private function sendPayLinkEmail(string $toEmail, string $subject, string $bodyText, string $payUrl, string $storeName, int $storeId = 0): bool
    {
        $cleanTo      = trim(preg_replace('/[\r\n]+/', '', $toEmail));
        $cleanSubject = trim(preg_replace('/[\r\n]+/', ' ', $subject));
        if ($cleanTo === '' || filter_var($cleanTo, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        try {
            $engine = (string)($this->getStoreConfigValue($storeId, 'config_mail_engine', 'mail') ?: 'mail');
            $mail = new \Mail($engine);
            $mail->parameter     = $this->getStoreConfigValue($storeId, 'config_mail_parameter', '');
            $mail->smtp_hostname = $this->getStoreConfigValue($storeId, 'config_mail_smtp_hostname', '');
            $mail->smtp_username = $this->getStoreConfigValue($storeId, 'config_mail_smtp_username', '');
            $mail->smtp_password = html_entity_decode((string)$this->getStoreConfigValue($storeId, 'config_mail_smtp_password', ''), ENT_QUOTES, 'UTF-8');
            $mail->smtp_port     = $this->getStoreConfigValue($storeId, 'config_mail_smtp_port', 25);
            $mail->smtp_timeout  = $this->getStoreConfigValue($storeId, 'config_mail_smtp_timeout', 5);

            $mail->setTo($cleanTo);
            $mail->setFrom((string)$this->getStoreConfigValue($storeId, 'config_email', ''));
            $mail->setSender($storeName !== '' ? $storeName : 'Интернет-магазин');
            $mail->setSubject($cleanSubject);
            $mail->setText($bodyText);

            $safeBodyHtml = nl2br(htmlspecialchars($bodyText, ENT_QUOTES, 'UTF-8'));
            $safeUrl      = htmlspecialchars($payUrl, ENT_QUOTES, 'UTF-8');
            $safeStore    = htmlspecialchars($storeName, ENT_QUOTES, 'UTF-8');
            $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.6;color:#111317;max-width:600px;margin:0 auto;padding:20px;border:1px solid #e5e7eb;border-radius:8px;">'
                . '<div style="font-size:16px;font-weight:700;margin-bottom:14px;">' . $safeStore . '</div>'
                . '<div style="margin-bottom:18px;">' . $safeBodyHtml . '</div>'
                . '<div style="margin:20px 0;"><a href="' . $safeUrl . '" style="display:inline-block;background:#FFDD2D;color:#111317;text-decoration:none;font-weight:700;padding:12px 22px;border-radius:6px;">Перейти к оплате</a></div>'
                . '</div>';
            $mail->setHtml($html);
            $mail->send();
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function renderPayStatusPage(string $title, string $message): void
    {
        $storeName = htmlspecialchars(html_entity_decode((string)$this->config->get('config_name'), ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $homeUrl   = htmlspecialchars($this->url->link('common/home', '', true), ENT_QUOTES, 'UTF-8');
        $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $safeMsg   = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');

        $html = '<!doctype html><html lang="ru"><head><meta charset="utf-8"/>'
            . '<meta name="viewport" content="width=device-width,initial-scale=1"/>'
            . '<title>' . $safeTitle . ' — ' . $storeName . '</title>'
            . '<style>body{margin:0;background:#f5f7fa;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#111317;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:20px;}'
            . '.card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;max-width:460px;width:100%;padding:28px 26px;box-shadow:0 8px 24px rgba(15,23,42,.06);text-align:center;}'
            . '.brand{font-size:12px;text-transform:uppercase;letter-spacing:.06em;color:#64748b;margin-bottom:10px;}'
            . 'h1{font-size:20px;margin:0 0 10px;line-height:1.3;}'
            . 'p{font-size:14px;line-height:1.55;color:#475569;margin:0 0 22px;}'
            . 'a.btn{display:inline-block;background:#FFDD2D;color:#111317;text-decoration:none;font-weight:600;padding:10px 20px;border-radius:8px;font-size:14px;}</style>'
            . '</head><body><div class="card">'
            . '<div class="brand">' . $storeName . '</div>'
            . '<h1>' . $safeTitle . '</h1>'
            . '<p>' . $safeMsg . '</p>'
            . '<a class="btn" href="' . $homeUrl . '">Вернуться в магазин</a>'
            . '</div></body></html>';

        $this->response->addHeader('Content-Type: text/html; charset=utf-8');
        $this->response->setOutput($html);
    }

    private function renderRepayPage(array $orderInfo, array $products, array $totals, string $sig, string $csrfToken): void
    {
        $orderId       = (int)($orderInfo['order_id'] ?? 0);
        $orderStoreId  = (int)($orderInfo['store_id'] ?? 0);
        $storeName     = htmlspecialchars(html_entity_decode((string)($orderInfo['store_name'] ?? $this->config->get('config_name')), ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        $currencyCode  = (string)($orderInfo['currency_code'] ?? $this->config->get('config_currency'));
        $currencyValue = (float)($orderInfo['currency_value'] ?? 1.0);
        $totalFmt      = htmlspecialchars($this->currency->format((float)($orderInfo['total'] ?? 0), $currencyCode, $currencyValue), ENT_QUOTES, 'UTF-8');

        $amount = $this->calculatePayableDetails($orderInfo, 'card')['final_kop'];
        $channels = $this->getCheckoutChannels($orderStoreId, $amount);
        $channelNotice = $this->checkoutChannelNotice($orderStoreId, $amount, $channels);
        if (!in_array(true, $channels, true)) {
            $this->renderPayStatusPage('Оплата недоступна', $channelNotice);
            return;
        }
        $enableCard = $channels['card'];
        $enableSbpQr = $channels['sbp_qr'];
        $defaultChannel = $enableCard ? 'card' : ($enableSbpQr ? 'sbp_qr' : 'tpay');
        $instructionRaw = trim((string)($this->hasStoreSetting($orderStoreId, 'payment_tbank_checkout_instruction') ? $this->getStoreSettingValue($orderStoreId, 'payment_tbank_checkout_instruction', '') : ''));

        $channelTotals = [];
        foreach (['card', 'sbp_qr', 'tpay'] as $ch) {
            $calc = $this->calculatePayableDetails($orderInfo, $ch);
            $channelTotals[$ch] = [
                'formatted' => $calc['final_formatted'],
                'note'      => $calc['note'],
            ];
        }
        $initialPayFmt  = htmlspecialchars((string)$channelTotals[$defaultChannel]['formatted'], ENT_QUOTES, 'UTF-8');
        $initialNoteEsc = htmlspecialchars((string)$channelTotals[$defaultChannel]['note'], ENT_QUOTES, 'UTF-8');

        $itemsHtml = '';
        foreach ($products as $prod) {
            $pName = htmlspecialchars(html_entity_decode((string)($prod['name'] ?? 'Товар'), ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
            $pQty  = (int)($prod['quantity'] ?? 1);
            $pSum  = htmlspecialchars($this->currency->format((float)($prod['total'] ?? 0), $currencyCode, $currencyValue), ENT_QUOTES, 'UTF-8');
            $itemsHtml .= '<tr><td>' . $pName . ' <span class="muted">× ' . $pQty . '</span></td><td class="num">' . $pSum . '</td></tr>';
        }
        $repayVouchers = $this->model_extension_payment_tbank->getOrderVouchers($orderId);
        foreach ($repayVouchers as $vRow) {
            $vDesc = htmlspecialchars(html_entity_decode((string)($vRow['description'] ?? 'Подарочный сертификат'), ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
            $vSum  = htmlspecialchars($this->currency->format((float)($vRow['amount'] ?? 0), $currencyCode, $currencyValue), ENT_QUOTES, 'UTF-8');
            $itemsHtml .= '<tr><td>' . $vDesc . ' <span class="muted">× 1</span></td><td class="num">' . $vSum . '</td></tr>';
        }
        $totalsHtml = '';
        foreach ($totals as $tot) {
            $code = (string)($tot['code'] ?? '');
            if ($code === 'sub_total') {
                continue;
            }
            $tTitle = htmlspecialchars(html_entity_decode((string)($tot['title'] ?? ''), ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8');
            $tVal   = htmlspecialchars($this->currency->format((float)($tot['value'] ?? 0), $currencyCode, $currencyValue), ENT_QUOTES, 'UTF-8');
            $rowCls = ($code === 'total') ? ' class="grand"' : '';
            $totalsHtml .= '<tr' . $rowCls . '><td>' . $tTitle . '</td><td class="num">' . $tVal . '</td></tr>';
        }

        $ui = $this->checkoutUi($channels, $defaultChannel, 'repay_channel');
        if ($channelNotice !== '') {
            $ui['checkout_methods'] .= '<p class="muted" data-tb-choice>' . htmlspecialchars($channelNotice, ENT_QUOTES, 'UTF-8') . '</p>';
        }

        $instructionRendered = $instructionRaw !== ''
            ? $this->renderTemplateTags($instructionRaw, $orderInfo, $defaultChannel)
            : '';
        $instrHtml = $instructionRendered !== ''
            ? '<div class="hold-note" style="background:#fffbeb;border-color:#fde68a;color:#78350f;">' . nl2br(htmlspecialchars($instructionRendered, ENT_QUOTES, 'UTF-8')) . '</div>'
            : '';
        $enableSavedCards = $this->hasStoreSetting($orderStoreId, 'payment_tbank_enable_saved_cards')
            ? (bool)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_enable_saved_cards', false)
            : false;
        $customerId       = $this->customer->isLogged() ? (int)$this->customer->getId() : 0;
        $orderCustomerId  = (int)($orderInfo['customer_id'] ?? 0);
        $isOrderOwner     = ($customerId > 0 && $orderCustomerId > 0 && $customerId === $orderCustomerId);

        $savedCardsHtml = '';
        $hasSavedCardsSection = false;
        $defaultSavedCardId = 0;
        if ($enableCard && $enableSavedCards && $isOrderOwner) {
            $hasSavedCardsSection = true;
            $this->model_extension_payment_tbank->ensureSavedCardsTable();
            $activeTerminal = trim((string)$this->getStoreSettingValue($orderStoreId, 'payment_tbank_terminal_key', ''));
            $rawCards = $this->model_extension_payment_tbank->getCustomerCards($customerId, $activeTerminal);
            // Pass 1: determine default non-expired saved card cleanly before rendering radio inputs
            $firstValidCardId = 0;
            foreach ($rawCards as $rc) {
                $expStr = (string)($rc['exp_date'] ?? '');
                if (self::isCardExpired($expStr)) {
                    continue;
                }
                $cid = (int)$rc['card_id'];
                if ($firstValidCardId === 0) {
                    $firstValidCardId = $cid;
                }
                if (!empty($rc['is_default'])) {
                    $defaultSavedCardId = $cid;
                    break;
                }
            }
            if ($defaultSavedCardId === 0) {
                $defaultSavedCardId = $firstValidCardId;
            }
            // Pass 2: render saved cards with exact single checked radio
            $cardsListHtml = '';
            foreach ($rawCards as $rc) {
                $expStr    = (string)($rc['exp_date'] ?? '');
                $isExp     = self::isCardExpired($expStr);
                $cid       = (int)$rc['card_id'];
                $brandEsc  = htmlspecialchars(self::detectCardBrand((string)($rc['pan'] ?? '')), ENT_QUOTES, 'UTF-8');
                $panEsc    = htmlspecialchars(self::formatMaskedPan((string)($rc['pan'] ?? '')), ENT_QUOTES, 'UTF-8');
                $expEsc    = htmlspecialchars(self::formatExpDate($expStr), ENT_QUOTES, 'UTF-8');
                $badgeHtml = $isExp
                    ? '<span class="card-badge is-exp">Срок истёк</span>'
                    : (!empty($rc['is_default']) ? '<span class="card-badge">Основная</span>' : '');
                $cardsListHtml .= '<label class="card-opt' . ($isExp ? ' is-exp' : '') . '">'
                    . '<input type="radio" name="repay_saved_card_id" value="' . $cid . '"' . ($isExp ? ' disabled' : ($cid === $defaultSavedCardId ? ' checked' : '')) . '/>'
                    . '<span class="card-brand">' . $brandEsc . '</span>'
                    . '<strong>' . $panEsc . '</strong>'
                    . ($expEsc !== '' ? '<span class="muted">до ' . $expEsc . '</span>' : '')
                    . $badgeHtml
                    . '</label>';
            }
            $manageCardsUrl = htmlspecialchars($this->url->link('extension/payment/tbank/cards', '', true), ENT_QUOTES, 'UTF-8');
            $savedCardsHtml = '<div id="repay-card-options" data-tb-choice style="' . ($defaultChannel === 'card' ? '' : 'display:none;') . '">';
            if ($cardsListHtml !== '') {
                $savedCardsHtml .= '<div class="cards-box">'
                    . '<div class="cards-head"><span>Оплата сохранённой картой в 1 клик</span><a href="' . $manageCardsUrl . '" style="font-size:12px;color:#2563eb;text-decoration:none;">Управлять</a></div>'
                    . $cardsListHtml
                    . '<label class="card-opt"><input type="radio" name="repay_saved_card_id" value="0"' . ($defaultSavedCardId === 0 ? ' checked' : '') . '/><span>Оплатить новой банковской картой</span></label>'
                    . '</div>';
            }
            $savedCardsHtml .= '<label id="repay-save-card-wrap" style="' . ($cardsListHtml !== '' && $defaultSavedCardId > 0 ? 'display:none;' : 'display:flex;') . 'align-items:center;gap:8px;font-size:13px;color:#334155;margin-bottom:14px;cursor:pointer;">'
                . '<input type="checkbox" id="input-repay-save-card" value="1" style="margin:0;accent-color:#111317;"/>'
                . '<span>Сохранить карту для быстрой оплаты следующих заказов в 1 клик</span>'
                . '</label></div>';
        }

        $jsonFlags   = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP;
        $repayPayUrl = json_encode(str_replace('&amp;', '&', $this->url->link('extension/payment/tbank/repayPay', '', true)), $jsonFlags);
        $statusUrl   = json_encode(str_replace('&amp;', '&', $this->url->link('extension/payment/tbank/checkStatus', self::repayReturnQuery($orderId), true)), $jsonFlags);
        $successUrl  = json_encode(str_replace('&amp;', '&', $this->url->link('extension/payment/tbank/success', self::repayReturnQuery($orderId), true)), $jsonFlags);
        $homeUrl     = htmlspecialchars($this->url->link('common/home', '', true), ENT_QUOTES, 'UTF-8');
        $jsSig       = json_encode($sig, $jsonFlags);
        $jsCsrf      = json_encode($csrfToken, $jsonFlags);
        $jsChTotals  = json_encode($channelTotals, $jsonFlags);

        $theme = (string)($this->config->get('theme_default_directory') ?: $this->config->get('config_template') ?: 'default');
        $theme = preg_match('/^[a-zA-Z0-9_-]+$/D', $theme) ? $theme : 'default';
        $basePath = rtrim((string)parse_url((string)($this->config->get('config_url') ?: (defined('HTTP_SERVER') ? HTTP_SERVER : '/')), PHP_URL_PATH), '/') . '/';
        $themeCss = '';
        foreach (['view/theme/' . $theme . '/stylesheet/stylesheet.css', 'view/stylesheet/stylesheet.css'] as $sheet) {
            if (is_file(DIR_APPLICATION . $sheet)) {
                $themeCss = '<link rel="stylesheet" href="' . htmlspecialchars($basePath . 'catalog/' . $sheet, ENT_QUOTES, 'UTF-8') . '">';
                break;
            }
        }

        $html = '<!doctype html><html lang="ru"><head><meta charset="utf-8"/>'
            . '<meta name="viewport" content="width=device-width,initial-scale=1"/>'
            . '<title>Оплата заказа #' . $orderId . ' — ' . $storeName . '</title>'
            . '<style>*{box-sizing:border-box}body{margin:0;background:#f5f7fa;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#111317;padding:24px 16px;}'
            . '.wrap{max-width:560px;margin:0 auto;background:#fff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;box-shadow:0 8px 24px rgba(15,23,42,.06);}'
            . '.head{background:#111317;color:#fff;padding:20px 24px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;}'
            . '.brand{font-size:12px;color:#cbd5e1;margin-bottom:4px;}.title{font-size:19px;font-weight:700;}.sum{font-size:20px;font-weight:700;color:#FFDD2D;font-variant-numeric:tabular-nums;}'
            . '.body{padding:22px 24px;}table{width:100%;border-collapse:collapse;margin-bottom:18px;font-size:13.5px;}'
            . 'td{padding:8px 0;border-bottom:1px solid #f1f5f9;vertical-align:top;}.num{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums;font-weight:500;}'
            . 'tr.grand td{border-top:2px solid #e2e8f0;border-bottom:0;padding-top:11px;font-weight:700;font-size:15px;}.muted{color:#64748b;font-size:12.5px;}'
            . '.hold-note{font-size:12px;color:#475569;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:10px 12px;margin-bottom:14px;}'
            . '.cards-box{border:1px solid #e2e8f0;border-radius:8px;padding:10px 12px;background:#f8fafc;margin-bottom:12px;}'
            . '.cards-head{display:flex;align-items:center;justify-content:space-between;font-size:12.5px;font-weight:600;color:#334155;margin-bottom:8px;}'
            . '.card-opt{display:flex;align-items:center;gap:8px;padding:7px 9px;border:1px solid #e2e8f0;border-radius:6px;background:#fff;margin-bottom:6px;font-size:13px;cursor:pointer;}'
            . '.card-opt:last-child{margin-bottom:0;}.card-opt.is-exp{opacity:.55;cursor:not-allowed;}.card-opt input{margin:0;accent-color:#111317;}'
            . '.card-brand{background:#111317;color:#FFDD2D;font-size:10.5px;font-weight:700;padding:1px 6px;border-radius:4px;}'
            . '.card-badge{margin-left:auto;font-size:11px;padding:1px 6px;border-radius:4px;background:#e2e8f0;color:#334155;}.card-badge.is-exp{background:#fee2e2;color:#991b1b;}'
            . '.err{display:none;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;border-radius:8px;padding:10px 12px;font-size:13px;margin-bottom:14px;}'
            . '.actions{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;}'
            . '.btn-primary{background:#324e42;color:#fff;border:0;border-radius:6px;cursor:pointer;}.btn-primary:disabled{opacity:.65;}'
            . '.back{font-size:13px;color:#475569;text-decoration:none;}</style>'
            . $themeCss
            . '</head><body><div class="wrap">'
            . '<div class="head"><div><div class="brand">' . $storeName . '</div><div class="title">Заказ №' . $orderId . ' к оплате</div></div><div class="sum" id="repay-head-sum">' . $initialPayFmt . '</div></div>'
            . '<div class="body">'
            . $instrHtml
            . '<table><tbody>' . $itemsHtml . $totalsHtml . '</tbody></table>'
            . $ui['checkout_methods']
            . $savedCardsHtml
            . '<div id="repay-calc-note" data-tb-choice class="hold-note" style="' . ($initialNoteEsc !== '' ? '' : 'display:none;') . '">' . $initialNoteEsc . '</div>'
            . '<div id="repay-err" class="err"></div>'
            . $ui['checkout_panel']
            . '<div class="actions" data-tb-choice><a class="back" href="' . $homeUrl . '">Вернуться в магазин</a><button type="button" id="btn-repay-submit" class="btn btn-primary tb-action">' . ($hasSavedCardsSection && $defaultChannel === 'card' && $defaultSavedCardId > 0 ? ('Оплатить в 1 клик ' . $initialPayFmt) : ('Оплатить ' . $initialPayFmt)) . '</button></div>'
            . '</div></div><script>(function(){'
            . 'var PAY_URL=' . $repayPayUrl . ',STATUS_URL=' . $statusUrl . ',SUCCESS_URL=' . $successUrl . ',ORDER_ID=' . $orderId . ',SIG=' . $jsSig . ',CSRF=' . $jsCsrf . ',CH_TOTALS=' . $jsChTotals . ';'
            . 'var pollT=null,pollBusy=false,btn=document.getElementById("btn-repay-submit"),headSum=document.getElementById("repay-head-sum"),noteEl=document.getElementById("repay-calc-note"),cardOptsEl=document.getElementById("repay-card-options"),saveWrapEl=document.getElementById("repay-save-card-wrap"),saveCbEl=document.getElementById("input-repay-save-card"),errEl=document.getElementById("repay-err"),origText=btn.textContent;'
            . 'function getSelectedSavedCardId(){var el=document.querySelector("input[name=\"repay_saved_card_id\"]:checked");return el?(parseInt(el.value,10)||0):0;}'
            . 'function setBusy(busy){btn.disabled=busy;document.querySelector(".tb-methods").disabled=busy;}'
            . 'function syncChannelUi(){var chEl=document.querySelector("input[name=\"repay_channel\"]:checked"),ch=chEl?chEl.value:"card",isCard=(ch==="card"),savedId=isCard?getSelectedSavedCardId():0,info=CH_TOTALS&&CH_TOTALS[ch]?CH_TOTALS[ch]:null;Array.prototype.forEach.call(document.querySelectorAll(".tb-option"),function(label){label.classList.toggle("is-selected",label.querySelector("input").checked);});if(cardOptsEl){cardOptsEl.style.display=isCard?"block":"none";}if(saveWrapEl){saveWrapEl.style.display=(isCard&&savedId===0)?"flex":"none";}if(info){if(headSum)headSum.textContent=info.formatted;origText=(savedId>0?"Оплатить в 1 клик ":"Оплатить ")+info.formatted;if(!btn.disabled)btn.textContent=origText;if(noteEl){noteEl.textContent=info.note||"";noteEl.style.display=info.note?"block":"none";}}}'
            . 'Array.prototype.forEach.call(document.querySelectorAll("input[name=\"repay_channel\"], input[name=\"repay_saved_card_id\"]"),function(el){el.addEventListener("change",syncChannelUi);});'
            . 'syncChannelUi();'
            . 'function stopAll(){if(pollT){clearTimeout(pollT);pollT=null;}pollBusy=false;}'
            . 'window.addEventListener("beforeunload",stopAll);'
            . 'function checkStatusOnce(pid,onDone){if(!pid||pollBusy){if(typeof onDone==="function")onDone(null);return;}pollBusy=true;var sep=STATUS_URL.indexOf("?")!==-1?"&":"?";fetch(STATUS_URL+sep+"payment_id="+encodeURIComponent(pid),{cache:"no-store"}).then(function(r){return r.json();}).then(function(st){pollBusy=false;if(st&&st.paid){stopAll();window.location.href=SUCCESS_URL;return;}if(st&&st.failed){stopAll();errEl.textContent="Оплата не завершена ("+(st.status||"REJECTED")+"). Попробуйте снова.";errEl.style.display="block";setBusy(false);syncChannelUi();return;}if(onDone)onDone(st);}).catch(function(){pollBusy=false;if(onDone)onDone(null);});}'
            . 'function startAdaptivePoll(pid,ttl){var maxSec=Math.min(3600,Math.max(120,parseInt(ttl,10)||3600)),started=Date.now();function nextTick(){var elapsed=(Date.now()-started)/1000;if(elapsed>=maxSec){stopAll();setBusy(false);syncChannelUi();return;}var delay=elapsed<300?3000:(elapsed<900?5000:10000);pollT=setTimeout(function(){checkStatusOnce(pid,function(){if(pollT!==null)nextTick();});},delay);}nextTick();}'
            . 'btn.addEventListener("click",function(){stopAll();errEl.style.display="none";var chEl=document.querySelector("input[name=\"repay_channel\"]:checked"),ch=chEl?chEl.value:"card",savedId=(ch==="card")?getSelectedSavedCardId():0,saveCard=(ch==="card"&&savedId===0&&saveCbEl&&saveCbEl.checked)?1:0;setBusy(true);btn.textContent=savedId>0?"Оплата в 1 клик...":"Создание платежа...";'
            . 'var fd=new FormData();fd.append("order_id",String(ORDER_ID));fd.append("sig",SIG);fd.append("csrf_token",CSRF);fd.append("channel",ch);fd.append("saved_card_id",String(savedId));fd.append("save_card",String(saveCard));'
            . 'fetch(PAY_URL,{method:"POST",body:fd}).then(function(r){return r.json();}).then(function(res){'
            . 'if(!res||!res.success){if(res&&res.fallback_to_new_card){var nr=document.querySelector("input[name=\"repay_saved_card_id\"][value=\"0\"]");if(nr)nr.checked=true;}errEl.textContent=(res&&res.error)?res.error:"Не удалось создать платёж.";errEl.style.display="block";setBusy(false);syncChannelUi();return;}'
            . 'if(res.paid&&res.redirect){window.location.href=String(res.redirect).replace(/&amp;/g,"&");return;}'
            . 'if(res.pending&&res.payment_id){btn.textContent=res.message||"Проверка статуса оплаты...";startAdaptivePoll(res.payment_id,180);return;}'
            . 'var hasQrImg=Boolean(res.qr_img_src&&res.qr_img_src.indexOf("data:image/svg+xml;base64,")===0);'
            . 'var hasQrPayload=Boolean(res.qr_payload&&/^https:\/\//i.test(res.qr_payload));'
            . 'if(ch==="sbp_qr"&&(hasQrImg||hasQrPayload)){'
            . 'var panel=document.querySelector(".tb-sbp"),scope=panel.parentNode;scope.classList.add("tb-paying");'
            . 'window.TbankSbp(panel,res,{statusUrl:STATUS_URL,amount:headSum.textContent,multiple:document.querySelectorAll(".tb-option").length>1,'
            . 'paid:function(){window.location.href=SUCCESS_URL;},restore:function(retry){scope.classList.remove("tb-paying");setBusy(false);syncChannelUi();btn.focus();if(retry)btn.click();}});return;}'
            . 'if(res.payment_url&&/^https:\/\//i.test(res.payment_url)){window.location.href=res.payment_url;}else{errEl.textContent="Не получена ссылка на оплату.";errEl.style.display="block";setBusy(false);syncChannelUi();}'
            . '}).catch(function(){errEl.textContent="Ошибка соединения с сервером магазина.";errEl.style.display="block";setBusy(false);syncChannelUi();});});'
            . '})();</script></body></html>';

        $this->response->addHeader('Content-Type: text/html; charset=utf-8');
        $this->response->setOutput($html);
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

    private function resolveBankCurrencySymbol(array $tx, int $storeId): string
    {
        $pricing = json_decode((string)($tx['pricing_json'] ?? ''), true);
        $currency = $pricing['currency'] ?? '';
        if ($currency === '' && $tx && $this->getStoreSettingValue($storeId, 'payment_tbank_bank_currency', 'RUB') === 'store') {
            $currency = strtoupper(trim((string)$this->getStoreConfigValue($storeId, 'config_currency', 'RUB')));
        }
        return $currency === '' || in_array($currency, ['RUB', 'RUR'], true) ? '₽' : $currency;
    }

    private function cfgBool(string $key, bool $default): bool
    {
        return $this->config->has($key) ? (bool)$this->config->get($key) : $default;
    }

    private function resolveBankRate(int $storeId = 0): float
    {
        $base = strtoupper(trim((string)($this->getStoreConfigValue($storeId, 'config_currency', 'RUB') ?: 'RUB')));
        require_once DIR_SYSTEM . 'library/tbank/TbankStoreSettings.php';
        return \TbankStoreSettings::bankRate($this->currency ?? null, $base);
    }

    private function calculatePayableDetails(array $orderInfo, string $channel): array
    {
        $orderId       = (int)($orderInfo['order_id'] ?? 0);
        $orderStoreId  = (int)($orderInfo['store_id'] ?? $this->config->get('config_store_id'));
        $rate      = $this->resolveBankRate($orderStoreId);
        $bankTotal = (float)($orderInfo['total'] ?? 0) * $rate;
        $fullKop   = max(0, (int)round($bankTotal * 100));

        $amountMode = (string)($this->getStoreSettingValue($orderStoreId, 'payment_tbank_amount_mode', 'full') ?: 'full');
        if (!in_array($amountMode, ['full', 'without_shipping', 'percent', 'fixed'], true)) {
            $amountMode = 'full';
        }

        $notes  = [];
        $baseKop = $fullKop;

        if ($amountMode === 'without_shipping' && $orderId > 0) {
            $totals  = $this->model_extension_payment_tbank->getOrderTotals($orderId);
            $shipKop = 0;
            foreach ($totals as $tot) {
                if (($tot['code'] ?? '') === 'shipping') {
                    $shipKop += (int)round((float)($tot['value'] ?? 0) * $rate * 100);
                }
            }
            if ($shipKop > 0 && $fullKop > $shipKop) {
                $baseKop = max(100, $fullKop - $shipKop);
                $notes[] = 'Без учёта стоимости доставки';
            }
        } elseif ($amountMode === 'percent') {
            $pct = (float)($this->hasStoreSetting($orderStoreId, 'payment_tbank_prepayment_percent') ? $this->getStoreSettingValue($orderStoreId, 'payment_tbank_prepayment_percent', 30) : 30);
            $pct = max(1.0, min(100.0, $pct));
            $baseKop = max(100, (int)round($fullKop * ($pct / 100.0)));
            if ($pct < 99.99) {
                $notes[] = 'Предоплата ' . rtrim(rtrim(number_format($pct, 1, '.', ''), '0'), '.') . '%';
            }
        } elseif ($amountMode === 'fixed') {
            $fixedRub = (float)($this->hasStoreSetting($orderStoreId, 'payment_tbank_prepayment_fixed') ? $this->getStoreSettingValue($orderStoreId, 'payment_tbank_prepayment_fixed', 1000) : 1000);
            $fixedKop = max(100, (int)round($fixedRub * 100));
            $baseKop  = min($fullKop, $fixedKop);
            if ($baseKop < $fullKop) {
                $notes[] = 'Фиксированная предоплата';
            }
        }

        // A checkout channel never changes the retail price. OpenCart totals can apply
        // ordinary coupons or promotions before the shopper selects a payment channel.
        $baseKop = min($fullKop, $baseKop);
        $finalKop = $baseKop;
        $discountKop = 0;
        $feeKop = 0;

        $finalFormatted = number_format($finalKop / 100, ($finalKop % 100 === 0 ? 0 : 2), '.', ' ') . ' ₽';

        return [
            'amount_mode'     => $amountMode,
            'rate_to_bank'    => $rate,
            'currency_symbol' => '₽',
            'bank_currency'   => 'RUB',
            'full_kop'        => $fullKop,
            'base_kop'        => $baseKop,
            'discount_kop'    => $discountKop,
            'fee_kop'         => $feeKop,
            'final_kop'       => $finalKop,
            'final_formatted' => $finalFormatted,
            'note'            => implode(' · ', $notes),
        ];
    }

    private function clearCheckoutSessionAfterSuccess(): void
    {
        if (isset($this->session->data['order_id'])) {
            $this->cart->clear();
            unset(
                $this->session->data['shipping_method'],
                $this->session->data['shipping_methods'],
                $this->session->data['payment_method'],
                $this->session->data['payment_methods'],
                $this->session->data['guest'],
                $this->session->data['comment'],
                $this->session->data['order_id'],
                $this->session->data['coupon'],
                $this->session->data['reward'],
                $this->session->data['voucher'],
                $this->session->data['vouchers'],
                $this->session->data['totals']
            );
        }
    }

    /**
     * Expands template tags ({order_id}, {total}, {pay_url}, {commission}, {discount}, {customer_name}, {store_name})
     * used in checkout instruction and custom success/fail pages.
     */
    private function renderTemplateTags(string $template, ?array $orderInfo, string $channel = 'card'): string
    {
        $template = trim($template);
        if ($template === '') {
            return '';
        }

        $orderStoreId = (int)($orderInfo['store_id'] ?? $this->config->get('config_store_id'));
        $rawStoreName = (is_array($orderInfo) && trim((string)($orderInfo['store_name'] ?? '')) !== '')
            ? (string)$orderInfo['store_name']
            : (string)$this->getStoreConfigValue($orderStoreId, 'config_name', '');
        $storeName = html_entity_decode($rawStoreName, ENT_QUOTES, 'UTF-8');
        $orderId   = (int)($orderInfo['order_id'] ?? 0);

        $customerName = '';
        if (is_array($orderInfo)) {
            $customerName = trim((string)($orderInfo['firstname'] ?? '') . ' ' . (string)($orderInfo['lastname'] ?? ''));
        }
        if ($customerName === '') {
            $customerName = 'Покупатель';
        }

        $currencyCode  = (string)($orderInfo['currency_code'] ?? $this->getStoreConfigValue($orderStoreId, 'config_currency', 'RUB'));
        $currencyValue = (float)($orderInfo['currency_value'] ?? 1.0);
        $totalFmt      = is_array($orderInfo)
            ? $this->currency->format((float)($orderInfo['total'] ?? 0), $currencyCode, $currencyValue)
            : '';
        $payUrl       = is_array($orderInfo) ? $this->buildSignedPayUrl($orderInfo, $orderStoreId) : '';
        $calc         = is_array($orderInfo)
            ? $this->calculatePayableDetails($orderInfo, $channel)
            : ['fee_kop' => 0, 'discount_kop' => 0, 'currency_symbol' => '₽'];
        $currSymbol   = (string)($calc['currency_symbol'] ?? '₽');

        $replace = [
            '{order_id}'      => $orderId > 0 ? (string)$orderId : '',
            '{total}'         => $totalFmt,
            '{pay_url}'       => $payUrl,
            '{commission}'    => number_format(((int)$calc['fee_kop']) / 100, 2, '.', ' ') . ' ' . $currSymbol,
            '{discount}'      => number_format(((int)$calc['discount_kop']) / 100, 2, '.', ' ') . ' ' . $currSymbol,
            '{customer_name}' => $customerName,
            '{store_name}'    => $storeName,
        ];

        return trim(strtr($template, $replace));
    }

    private function renderCustomOutcomePage(string $headline, string $template, array $orderInfo, ?array $tx, bool $isSuccess): void
    {
        $orderId      = (int)($orderInfo['order_id'] ?? 0);
        $orderStoreId = (int)($orderInfo['store_id'] ?? $this->config->get('config_store_id'));
        $storeName    = html_entity_decode((string)($orderInfo['store_name'] ?? $this->config->get('config_name')), ENT_QUOTES, 'UTF-8');
        $payUrl       = $this->buildSignedPayUrl($orderInfo, $orderStoreId);
        $channel      = (string)($tx['payment_channel'] ?? 'card');

        $rendered = $this->renderTemplateTags($template, $orderInfo, $channel);
        $safeBody = nl2br(htmlspecialchars($rendered, ENT_QUOTES, 'UTF-8'));
        $safeStore = htmlspecialchars($storeName, ENT_QUOTES, 'UTF-8');
        $safeTitle = htmlspecialchars($headline, ENT_QUOTES, 'UTF-8');
        $homeUrl   = htmlspecialchars($this->url->link('common/home', '', true), ENT_QUOTES, 'UTF-8');
        $acctUrl   = htmlspecialchars($this->url->link('account/order', '', true), ENT_QUOTES, 'UTF-8');
        $repayEsc  = htmlspecialchars($payUrl !== '' ? $payUrl : $this->url->link('checkout/checkout', '', true), ENT_QUOTES, 'UTF-8');
        $badgeColor = $isSuccess ? '#047857' : '#b91c1c';
        $badgeBg    = $isSuccess ? '#ecfdf5' : '#fef2f2';
        $badgeText  = $isSuccess ? 'Успешно' : 'Требует внимания';

        $actionBtn = $isSuccess
            ? '<a class="btn" href="' . $acctUrl . '">Мои заказы</a>'
            : '<a class="btn" href="' . $repayEsc . '">Попробовать оплатить снова</a>';

        $html = '<!doctype html><html lang="ru"><head><meta charset="utf-8"/>'
            . '<meta name="viewport" content="width=device-width,initial-scale=1"/>'
            . '<title>' . $safeTitle . ' — ' . $safeStore . '</title>'
            . '<style>body{margin:0;background:#f5f7fa;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#111317;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:20px;}'
            . '.card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;max-width:520px;width:100%;padding:28px 26px;box-shadow:0 8px 24px rgba(15,23,42,.06);}'
            . '.top{display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;}'
            . '.brand{font-size:12px;text-transform:uppercase;letter-spacing:.06em;color:#64748b;}'
            . '.badge{font-size:12px;font-weight:600;padding:3px 10px;border-radius:6px;background:' . $badgeBg . ';color:' . $badgeColor . ';}'
            . 'h1{font-size:20px;margin:0 0 12px;line-height:1.3;}'
            . '.msg{font-size:14px;line-height:1.6;color:#334155;margin:0 0 22px;}'
            . '.actions{display:flex;flex-wrap:wrap;gap:10px;align-items:center;}'
            . 'a.btn{display:inline-block;background:#FFDD2D;color:#111317;text-decoration:none;font-weight:600;padding:10px 18px;border-radius:8px;font-size:14px;}'
            . 'a.sec{display:inline-block;color:#475569;text-decoration:none;font-size:13.5px;padding:10px 12px;}</style>'
            . '</head><body><div class="card">'
            . '<div class="top"><span class="brand">' . $safeStore . ' · Заказ #' . $orderId . '</span><span class="badge">' . $badgeText . '</span></div>'
            . '<h1>' . $safeTitle . '</h1>'
            . '<div class="msg">' . $safeBody . '</div>'
            . '<div class="actions">' . $actionBtn . '<a class="sec" href="' . $homeUrl . '">На главную</a></div>'
            . '</div></body></html>';

        $this->response->addHeader('Content-Type: text/html; charset=utf-8');
        $this->response->setOutput($html);
    }

    private function mapStatusToOrderStatusId(string $status, int $storeId = 0): int
    {
        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        $key = TbankApi::getOrderStatusSettingKey($status);
        if ($key === '') {
            return 0;
        }
        return (int)$this->getStoreSettingValue($storeId, $key, 0);
    }

    private function getStateForPayment(int $storeId, array $tx, string $paymentId): array
    {
        try {
            return $this->createApiClient($storeId, (string)$tx['terminal_key'])->getState($paymentId);
        } catch (\RuntimeException $error) {
            return [];
        }
    }

    private function createApiClient(?int $storeId = null, ?string $paymentTerminal = null): TbankApi
    {
        $storeId = $storeId ?? (int)$this->config->get('config_store_id');
        $options = $this->storeSettings()->gatewayOptions($storeId, $paymentTerminal);
        if (!$options) {
            throw new \RuntimeException('Нет реквизитов терминала исходного платежа. Проверьте подключения выбранной витрины.');
        }
        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        $this->load->model('extension/payment/tbank');
        $options['logging_enabled'] = (bool)$this->getStoreSettingValue($storeId, 'payment_tbank_logging_enabled', false);
        $options['mask_sensitive'] = (bool)$this->getStoreSettingValue($storeId, 'payment_tbank_mask_sensitive', true);
        return new TbankApi($options, function (string $level, string $method, array $context) {
            $this->model_extension_payment_tbank->addLog($level, $method, $context);
        });
    }

    /**
     * Ultra-cheap (< 0.1ms when cert is healthy) post-response hook that keeps Mincifry TLS bundle fresh
     * without requiring Cron or opening the admin settings page.
     */
    private function scheduleSilentCertMaintenance(): void
    {
        $sslMode = trim((string)$this->config->get('payment_tbank_ssl_mode'));
        if ($sslMode !== '' && $sslMode !== 'mincifry_bundle') {
            return;
        }
        require_once DIR_SYSTEM . 'library/tbank/TbankApi.php';
        $this->load->model('extension/payment/tbank');
        $model = $this->model_extension_payment_tbank;
        TbankApi::scheduleBackgroundCertMaintenance(static function (string $level, string $method, array $context) use ($model): void {
            $model->addLog($level, $method, $context);
        });
    }

    private function sendJson(array $payload): void
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        $this->response->addHeader('Content-Type: application/json; charset=utf-8');
        $this->response->addHeader('X-Content-Type-Options: nosniff');
        $this->response->addHeader('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        $this->response->addHeader('Pragma: no-cache');
        $this->response->setOutput(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function respondPlain(int $httpCode, string $body): void
    {
        http_response_code($httpCode);
        $this->response->addHeader('Content-Type: text/plain; charset=utf-8');
        $this->response->setOutput($body);
    }
}
