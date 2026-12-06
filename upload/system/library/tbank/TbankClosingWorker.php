<?php

require_once __DIR__ . '/TbankOperations.php';
require_once __DIR__ . '/TbankReceiptBuilder.php';
require_once __DIR__ . '/TbankClosingReceipt.php';
require_once __DIR__ . '/TbankApi.php';

/** Delivers a queued receipt under the same payment lock as admin actions and bank notifications. */
final class TbankClosingWorker
{
    private $db;
    private $operations;

    public function __construct($db)
    {
        $this->db = $db;
        $this->operations = new TbankOperations($db);
    }

    public function run(array $job, array $settings, callable $gateway, callable $log): void
    {
        if ((int)$job['next_attempt'] <= 0 || (int)$job['next_attempt'] > time()) {
            return;
        }
        $orderId = (int)$job['order_id'];
        $order = $this->order($job);
        if (!$order || (int)$order['order_status_id'] !== (int)$job['delivery_status']
            || empty($settings['payment_tbank_fiscal_enabled'])
            || ($settings['payment_tbank_closing_receipt_mode'] ?? '') !== 'auto_on_status') {
            $this->operations->revokeDelivery($job);
            return;
        }

        $table = "`" . DB_PREFIX . "tbank_transaction`";
        $eligible = " WHERE order_id=" . $orderId
            . " AND status IN ('CONFIRMED','PARTIAL_REFUNDED')"
            . " AND COALESCE(NULLIF(confirmed_amount,0), amount) > COALESCE(refunded_amount,0)";
        $paid = $this->db->query("SELECT * FROM " . $table . $eligible . " ORDER BY transaction_id DESC LIMIT 2")->rows;
        if (!$paid) {
            $this->operations->postponeClosing($job);
            return;
        }

        if (count($paid) !== 1) {
            $log('WARNING', 'SendClosingReceipt:AutoSkipped', ['reason' => 'У заказа несколько оплаченных платежей.'], $orderId);
            $this->operations->finishClosing($job);
            return;
        }
        $pid = (string)$paid[0]['payment_id'];
        $lock = 'tbank_wh_' . substr($pid, 0, 32);
        $locked = $this->db->query("SELECT GET_LOCK('" . $this->db->escape($lock) . "', 0) AS acquired")->row;
        if (empty($locked['acquired'])) {
            $this->operations->postponeClosing($job);
            return;
        }
        try {
            $currentJob = $this->operations->closingJob($orderId);
            if (!$currentJob || $currentJob !== $job) {
                return;
            }
            $paid = $this->db->query("SELECT * FROM " . $table . $eligible . " ORDER BY transaction_id DESC LIMIT 2")->rows;
            $tx = $paid[0] ?? [];
            if (count($paid) !== 1 || (string)$tx['payment_id'] !== $pid) {
                $this->operations->postponeClosing($job);
                return;
            }
            if (!empty($tx['closing_receipt_sent']) || ($tx['closing_receipt_state'] ?? '') !== ''
                || TbankReceiptBuilder::recordedPrepayment($tx) === false) {
                $this->operations->finishClosing($job);
                return;
            }
            if (!empty($tx['reconcile_required']) || !empty($tx['order_sync_progress']) || !empty($tx['admin_refunded_pending'])) {
                $this->operations->postponeClosing($job);
                return;
            }
            try {
                $source = TbankReceiptBuilder::closingSource($tx, (string)$tx['terminal_key']);
                $rules = $source['marking_rules'] ?? null;
                if (($rules !== null && array_diff($rules, ['plain']))
                    || ($rules === null && !empty($settings['payment_tbank_marking_enabled']))) {
                    throw new \RuntimeException('Откройте заказ и проверьте необходимость DataMatrix для переданных позиций.');
                }
                if (!empty($settings['payment_tbank_marking_enabled'])) {
                    require_once __DIR__ . '/TbankMarkingPolicy.php';
                    $products = $this->db->query("SELECT order_product_id, product_id FROM `" . DB_PREFIX
                        . "order_product` WHERE order_id=" . $orderId)->rows;
                    $profile = TbankMarkingPolicy::local($this->db, (int)$job['store_id'], 'payment_tbank_mark_profile', false);
                    $rules = TbankMarkingPolicy::forPaidOrder($this->db, $products, $profile, $rules ?? []);
                    if (array_diff($rules, ['plain'])) {
                        throw new \RuntimeException('Каталог требует проверки маркировки. Откройте заказ и сверьте коды.');
                    }
                }
                $captured = json_decode((string)($tx['confirmed_items_json'] ?? ''), true);
                if (($captured['mode'] ?? '') === 'custom') {
                    throw new \RuntimeException('Фактические позиции списания требуют ручной сверки.');
                }
                $currentOrder = $this->order($job);
                if (!$currentOrder || (int)$currentOrder['order_status_id'] !== (int)$job['delivery_status']) {
                    $this->operations->revokeDelivery($job);
                    return;
                }
                $builder = new TbankReceiptBuilder([
                    'email_company' => $settings['payment_tbank_email_company'] ?? '',
                    'fallback_email' => $settings['payment_tbank_fallback_email'] ?? '',
                    'normalize_phone_e164' => !isset($settings['payment_tbank_normalize_phone_e164']) || !empty($settings['payment_tbank_normalize_phone_e164']),
                ]);
                $amount = (int)($tx['confirmed_amount'] ?? 0) ?: (int)$tx['amount'];
                $receipt = $builder->buildClosingFromSource($source, $currentOrder, $amount, $job['delivery_date']);
            } catch (\RuntimeException $error) {
                $log('WARNING', 'SendClosingReceipt:AutoSkipped', ['reason' => $error->getMessage()], $orderId, $pid);
                $this->operations->finishClosing($job);
                return;
            }

            $api = $gateway((string)$tx['terminal_key']);
            if (!$api) {
                $this->operations->postponeClosing($job);
                return;
            }
            $result = TbankClosingReceipt::deliver($this->db, $api, $tx, $receipt, true);
            $state = (string)($result['receipt_outcome'] ?? '');
            if (in_array($state, ['accepted', 'review', 'cashbox_missing'], true)) {
                $this->operations->finishClosing($job);
                $log($state === 'accepted' ? 'INFO' : 'WARNING', 'SendClosingReceipt:Auto', [
                    'outcome' => $state, 'amount_kop' => $amount,
                ], $orderId, $pid);
            } else {
                $this->operations->postponeClosing($job);
            }
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($lock) . "')");
        }
    }

    private function order(array $job): array
    {
        return $this->db->query("SELECT * FROM `" . DB_PREFIX . "order` WHERE order_id=" . (int)$job['order_id']
            . " AND store_id=" . (int)$job['store_id'])->row;
    }
}
