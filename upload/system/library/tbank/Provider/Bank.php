<?php
namespace OpenCarter\Tbank\Provider;
use OpenCarter\Acquiring\Core;
require_once dirname(__DIR__) . '/Core/Provider.php';
require_once dirname(__DIR__) . '/Application/PaymentModule.php';
require_once dirname(__DIR__) . '/Application/Storefront.php';
require_once dirname(__DIR__) . '/Presentation/OrderView.php';
require_once dirname(__DIR__) . '/Presentation/Controls.php';

require_once dirname(__DIR__) . '/Core/AdjustPayment.php';
require_once dirname(__DIR__) . '/Platform/AdjustmentJournal.php';
require_once dirname(__DIR__) . '/Platform/OrderEffects.php';
require_once __DIR__ . '/AdjustmentDecoder.php';
require_once __DIR__ . '/Settings.php';
require_once __DIR__.'/RegistryCsv.php';
require_once __DIR__ . '/TbankSettlement.php';

final class Bank implements Core\ProviderFactory
{
    public static function client(array $options, $log)
    {
        return new \TbankApi($options, $log);
    }

    public static function module()
    {
        static $module;
        if (!$module) $module = new Core\PaymentModule(self::forClient(null), require __DIR__.'/profile.php');
        return $module;
    }

    public static function channels($minimumQr)
    {
        $limits = self::module()->thresholds();
        if (isset($limits['sbp_qr'])) $limits['sbp_qr'] = $minimumQr;
        return $limits;
    }

    public static function form($prefix, array $data)
    {
        $module = self::module();
        $inputs = Core\Controls::inputs($module, $prefix, $data);
        $channels = [];
        foreach ($module->channels() as $code=>$spec) $channels[] = $inputs['enable_'.$code];
        $rates = Settings::vatOptions();
        $nav = Core\Controls::navigation($module,'tbank',$data,$module->sections(),'connection',
            $data['tx_total'] ?? count($data['transactions'] ?? []));
        $rows = Core\Controls::settingsRows($module,$prefix,$inputs);
        return ['acquiring_sections'=>$module->sections(),
            'status_fields'=>Core\Controls::statusFields($module,$prefix,$data,'tbank'),
            'acquiring_panel'=>Core\Controls::panelStart($data['text_edit'] ?? 'Настройки платёжного модуля Т-Банк'),
            'acquiring_documentation'=>Core\Controls::documentation($module),
            'acquiring_navigation'=>$nav,'acquiring_rows'=>$rows,
            'acquiring_settings_js'=>file_get_contents(dirname(__DIR__).'/Presentation/settings.js'),
            'acquiring_nav_js'=>file_get_contents(dirname(__DIR__).'/Presentation/navigation.js'),
            'acquiring_nav_css'=>file_get_contents(dirname(__DIR__).'/Presentation/navigation.css'),
            'acquiring_vat'=>$rates, 'acquiring_vat_json'=>json_encode($rates, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG),
            'acquiring_inputs'=>$inputs, 'acquiring_channels'=>implode("\n                  ", $channels)];
    }

    public static function forClient($client)
    {
        static $registry;
        if (!$registry) {
            $registry = new Core\Registry(['tbank' => new self()]);
        }
        // Never cache clients across stores or historic terminals.
        return $registry->connect('tbank', $client);
    }

    public static function actions($status)
    {
        return self::module()->actions(\TbankSettlement::phase($status));
    }

    public static function adjustable(array $tx)
    {
        $status = strtoupper(trim((string)($tx['status'] ?? '')));
        $initial = (int)($tx['amount'] ?? 0);
        $confirmed = (int)($tx['confirmed_amount'] ?? 0);
        $used = \TbankSettlement::cancelledAmount($tx, $status);
        return empty($tx['reconcile_required']) && strtolower(trim((string)($tx['amount_mode'] ?? ''))) !== 'unverified_webhook'
            && (($tx['pay_type'] ?? '') !== 'T' || \TbankSettlement::hasHoldAccounting($tx))
            && !\TbankSettlement::unknownRefundBase($tx, $status)
            && $confirmed >= 0 && $confirmed <= $initial && $used >= 0
            && Core\PaymentPolicy::limits($initial, $confirmed, $used)['remaining'] > 0;
    }

    public static function adjust($client, $model, array $tx, $action, Core\Adjustment $request, $amount)
    {
        $status = strtoupper(trim((string)($tx['status'] ?? '')));
        $limits = Core\PaymentPolicy::limits((int)($tx['amount'] ?? 0), (int)($tx['confirmed_amount'] ?? 0),
            \TbankSettlement::cancelledAmount($tx, $status));
        if (empty(self::actions($status)[$action]) || !self::adjustable($tx) || $request->id() !== (string)($tx['payment_id'] ?? '')
            || !is_int($amount) || $amount <= 0 || $amount > $limits['remaining']
            || ($request->amount() === null ? $amount !== (int)$tx['amount'] : $request->amount() !== $amount)
            || (\TbankSettlement::phase($status) === 'pending' && $request->amount() !== null)) {
            throw new \DomainException('Проверьте платёж, сумму и доступный остаток.');
        }
        $handler = new Core\AdjustPayment(
            self::forClient($client),
            new \OpenCarter\Tbank\Platform\AdjustmentJournal($model),
            new AdjustmentDecoder($tx['terminal_key'] ?? null, $amount)
        );
        return $handler->execute($action, $request, \TbankSettlement::phase($tx['status'] ?? ''), !empty($tx['reconcile_required']));
    }

    public function connect($client)
    {
        $bank = new Gateway($client);
        return new Core\Provider($bank, $bank, [
            'lookup' => $bank, 'capture' => $bank, 'release' => $bank, 'refund' => $bank,
            'verify' => $bank, 'close' => new Fiscal($client), 'qr' => $bank,
            'wallet' => $bank, 'cards' => $bank, 'diagnose' => $bank,
        ], [
            'capture' => ['phases' => ['held'], 'partial' => true],
            'release' => ['phases' => ['pending', 'held'], 'partial' => true],
            'refund' => ['phases' => ['paid', 'part_refunded'], 'partial' => true],
        ], new Core\CommerceServices(new RegistryCsv()));
    }
}

final class Gateway implements Core\PaymentCreator, Core\PaymentReader, Core\PaymentRecovery,
    Core\HoldCapturer, Core\HoldReleaser, Core\PaymentRefunder, Core\NotificationVerifier,
    Core\QrProvider, Core\WalletProvider, Core\SavedCardProvider, Core\ConnectionTester
{
    private $api;
    public function __construct($client) { $this->api = $client; }

    public function create(array $intent) { return $this->api->init($intent); }

    public function read($id)
    {
        $result = $this->api->getState($id);
        if (isset($result['PaymentId']) && (!is_scalar($result['PaymentId']) || (string)$result['PaymentId'] !== (string)$id)) {
            // Legacy consumers read evidence directly. Never let a foreign state advance a payment.
            $result = ['Success' => false, 'ErrorCode' => 'PAYMENT_MISMATCH'];
        }
        $valid = ($result['Success'] ?? null) === true && empty($result['_transport_error'])
            && isset($result['PaymentId']) && is_scalar($result['PaymentId']) && (string)$result['PaymentId'] === (string)$id;
        if (!$valid && !empty($result['Success'])) {
            // Callers also inspect raw evidence, so a malformed success must fail closed there too.
            $result = ['Success' => false, 'ErrorCode' => 'UNVERIFIED_PAYMENT'];
        }
        return new Core\Observation(
            $valid ? \TbankSettlement::phase($result['Status'] ?? '') : 'unknown',
            $valid ? \TbankSettlement::extractGatewayAmountKop($result) : null,
            $result
        );
    }

    public function lookup($reference) { return $this->api->checkOrder($reference); }
    public function capture(Core\Adjustment $command)
    {
        return $this->api->confirm($command->id(), $command->amount(), $command->receipt());
    }
    public function release(Core\Adjustment $command) { return $this->cancel($command); }
    public function refund(Core\Adjustment $command) { return $this->cancel($command); }
    private function cancel(Core\Adjustment $command)
    {
        return $this->api->cancel($command->id(), $command->amount(), $command->receipt(), $command->requestId());
    }
    public function verify(array $message) { return $this->api->verifyToken($message); }
    public function qr($id, $format) { return $this->api->getQr($id, $format); }
    public function walletStatus() { return $this->api->getTinkoffPayStatus(); }
    public function walletLink($id, $version) { return $this->api->getTinkoffPayLink($id, $version); }
    public function charge($id, $binding, $ip) { return $this->api->charge($id, $binding, $ip); }
    public function cards($customer) { return $this->api->getCardList($customer); }
    public function forget($customer, $binding) { return $this->api->removeCard($customer, $binding); }
    public function diagnose() { return $this->api->testConnection(); }
}

final class Fiscal implements Core\ClosingReceiptProvider
{
    private $api;
    public function __construct($client) { $this->api = $client; }
    public function close($id, array $receipt) { return $this->api->sendClosingReceipt($id, $receipt); }
}

final class CreationDecoder implements Core\CreationDecoder
{
    public function decode(array $response, $reference, $profile, $amount)
    {
        require_once dirname(__DIR__) . '/TbankInitRecovery.php';
        if (\TbankInitRecovery::definitiveRejection($response)) {
            return Core\Creation::rejected();
        }
        $id = (string)($response['PaymentId'] ?? '');
        if (($response['Success'] ?? null) !== true || !preg_match('/^[0-9]{1,32}$/D', $id)
            || (string)($response['TerminalKey'] ?? $profile) !== $profile
            || (string)($response['OrderId'] ?? $reference) !== $reference
            || (isset($response['Amount']) && \TbankSettlement::extractGatewayAmountKop($response) !== $amount)) {
            return Core\Creation::pending();
        }
        return Core\Creation::created($id, (string)($response['PaymentURL'] ?? ''));
    }
}
