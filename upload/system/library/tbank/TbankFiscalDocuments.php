<?php

require_once __DIR__ . '/TbankApi.php';

/** Issued documents belong to a payment. Its requests, callbacks and documents are different records. */
final class TbankFiscalDocuments
{
    const KINDS = ['prepayment' => 'Чек предоплаты', 'closing' => 'Закрывающий чек', 'sale' => 'Чек полного расчёта', 'refund' => 'Чек возврата'];
    const OPERATIONS = ['sell' => 'Приход', 'sell_refund' => 'Возврат прихода', 'buy' => 'Расход', 'buy_refund' => 'Возврат расхода'];

    // The browser can open the bank-supplied link. The shop never requests or proxies it.
    private static function httpsUrl($url): string
    {
        if (!is_string($url) || strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL)
            || strpbrk($url, "\\\r\n\t ") !== false || preg_match('/%0[ad]/i', $url)) {
            return '';
        }
        $parts = parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443)
            || !preg_match('/\A[a-z0-9-]+(?:\.[a-z0-9-]+)*\.[a-z]{2,63}\z/i', $parts['host'] ?? '')) {
            return '';
        }
        return $url;
    }

    private static function link(array $doc): string
    {
        $url = self::httpsUrl($doc['url'] ?? '');
        if ($url === '') return '';
        $path = (string)parse_url($url, PHP_URL_PATH);
        $host = strtolower(parse_url($url, PHP_URL_HOST));
        if ($host === 'ofd.ru') {
            if (!preg_match('~^/rec/\d{10,12}/\d{1,20}/(\d{16})/(\d{1,10})/(\d{1,10})/?$~D', $path, $parts)
                || $parts[1] !== $doc['fn'] || $parts[2] !== $doc['fd'] || $parts[3] !== $doc['fp']) return '';
        } elseif (trim($path, '/') === '' && !parse_url($url, PHP_URL_QUERY) && !parse_url($url, PHP_URL_FRAGMENT)) {
            return '';
        }
        $hosts = ['ofd.ru', 'check.ofd.ru', 'receipt.taxcom.ru', 'consumer.1-ofd.ru', 'lk.platformaofd.ru',
            'receipts.ru'];
        if (defined('TBANK_RECEIPT_HOSTS') && is_string(TBANK_RECEIPT_HOSTS)) {
            $hosts = array_merge($hosts, array_map('trim', explode(',', strtolower(TBANK_RECEIPT_HOSTS))));
        }
        return in_array($host, $hosts, true) ? $url : '';
    }

    private static function fromNotification(array $payload): array
    {
        $proof = TbankApi::fiscalNotificationLogContext($payload);
        if (($proof['Success'] ?? false) !== true || ($proof['ErrorCode'] ?? '') !== '0'
            || !isset($proof['FnNumber'], $proof['FiscalDocumentNumber'], $proof['FiscalDocumentAttribute'])) {
            return [];
        }
        $doc = ['fn' => $proof['FnNumber'], 'fd' => $proof['FiscalDocumentNumber'], 'fp' => $proof['FiscalDocumentAttribute']];
        $amount = $payload['Amount'] ?? null;
        if ((is_string($amount) || is_int($amount)) && preg_match('/\A[0-9]{1,14}\z/', (string)$amount)) {
            $doc['amount'] = ltrim((string)$amount, '0') ?: '0';
        }
        $date = $payload['ReceiptDatetime'] ?? '';
        if (is_string($date) && preg_match('/\A(\d{4})-(\d{2})-(\d{2})[T ](?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d{1,9})?)?(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)?\z/', $date, $m)
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            $doc['date'] = $date;
        }
        $type = $payload['Type'] ?? null;
        $operation = is_int($type) || is_string($type) ? strtolower((string)$type) : '';
        $aliases = ['income' => 'sell', 'incomereturn' => 'sell_refund', 'expense' => 'buy', 'expensereturn' => 'buy_refund',
            'sellreturn' => 'sell_refund', 'buyreturn' => 'buy_refund', '1' => 'sell', '2' => 'sell_refund', '3' => 'buy', '4' => 'buy_refund'];
        $operation = $aliases[$operation] ?? $operation;
        if (array_key_exists($operation, self::OPERATIONS)) $doc['operation'] = $operation;
        $ofd = $payload['Ofd'] ?? '';
        if (is_string($ofd) && preg_match('~\A[\p{L}\p{N} .«»"()_-]{1,96}\z~u', $ofd)) $doc['ofd'] = $ofd;
        $reg = $payload['EcrRegNumber'] ?? '';
        if (is_string($reg) && preg_match('/\A[0-9]{16}\z/', $reg)) $doc['reg'] = $reg;
        $url = self::httpsUrl($payload['Url'] ?? '');
        if ($url !== '') $doc['url'] = $url;
        return $doc;
    }

    private static function merge(array &$docs, array $new): void
    {
        if (!$new) return;
        $id = $new['fn'] . '-' . $new['fd'];
        if (!isset($docs[$id])) {
            $docs[$id] = $new;
            return;
        }
        $old = $docs[$id];
        foreach (['fp', 'amount', 'operation'] as $field) {
            if (isset($old[$field], $new[$field]) && $old[$field] !== $new[$field]) {
                $docs[$id]['conflict'] = true;
                return;
            }
        }
        // Keep local annotations and mail reservations when a later notification fills missing fields.
        $docs[$id] = $old + $new;
        if (isset($new['url']) && self::link($new) !== '') $docs[$id]['url'] = $new['url'];
    }

    public static function forPayment(array $tx): array
    {
        $stored = (string)($tx['fiscal_documents_json'] ?? '');
        if ($stored !== '') {
            $docs = json_decode($stored, true);
            if (!is_array($docs)) throw new \RuntimeException('Не удалось прочитать сохранённые чеки.');
            return $docs;
        }
        $docs = [];
        $legacy = json_decode((string)($tx['fiscal_evidence_json'] ?? ''), true);
        foreach (is_array($legacy) ? $legacy : [] as $event) {
            if (is_array($event)) self::merge($docs, self::fromNotification($event));
        }
        return $docs;
    }

    /** Caller holds the same per-payment lock used by the webhook and the order actions. */
    public static function save($db, array $tx, array $docs): void
    {
        $json = json_encode($docs, JSON_UNESCAPED_SLASHES);
        if ($json === false) throw new \RuntimeException('Не удалось сохранить реквизиты чека.');
        $db->query("UPDATE `" . DB_PREFIX . "tbank_transaction` SET `fiscal_documents_json` = '" . $db->escape($json)
            . "' WHERE `payment_id` = '" . $db->escape((string)$tx['payment_id']) . "' AND `order_id` = " . (int)$tx['order_id']);
    }

    public static function receive($db, array $tx, array $payload): void
    {
        $docs = self::forPayment($tx);
        $before = $docs;
        self::merge($docs, self::fromNotification($payload));
        // Migrate old evidence before the bounded event history can evict it.
        if ($docs !== $before || ($docs && empty($tx['fiscal_documents_json']))) self::save($db, $tx, $docs);
    }

    public static function view(array $doc): array
    {
        $operation = $doc['operation'] ?? '';
        $refund = in_array($operation, ['sell_refund', 'buy_refund'], true);
        $kind = $refund ? 'refund' : ($doc['kind'] ?? '');
        $title = self::KINDS[$kind] ?? 'Кассовый чек';
        $fields = [];
        if (isset($doc['amount'])) $fields['Сумма'] = number_format((float)$doc['amount'] / 100, 2, ',', ' ') . ' ₽';
        if (isset($doc['date'])) {
            $fields['Дата и время кассы'] = preg_replace('/^(\d{4})-(\d{2})-(\d{2})[T ]/', '$3.$2.$1 ', $doc['date']);
            $fields['Дата и время кассы'] = preg_replace('/(Z|[+-]\d\d:?\d\d)$/', ' $1', $fields['Дата и время кассы']);
        }
        if (array_key_exists($operation, self::OPERATIONS)) $fields['Операция'] = self::OPERATIONS[$operation];
        $fields += ['ФН' => $doc['fn'], 'ФД' => $doc['fd'], 'ФП' => $doc['fp']];
        if (isset($doc['ofd'])) $fields['Оператор'] = $doc['ofd'];
        if (isset($doc['reg'])) $fields['Рег. номер ККТ'] = $doc['reg'];
        $conflict = !empty($doc['conflict']);
        $url = self::link($doc);
        return ['title' => $title . ' · ФД ' . $doc['fd'], 'fields' => $fields, 'kind' => $kind,
            'editable' => !$conflict && !$refund, 'conflict' => $conflict,
            'url' => $conflict ? '' : $url, 'untrusted' => !empty($doc['url']) && $url === ''];
    }
}
