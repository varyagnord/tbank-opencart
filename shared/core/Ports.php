<?php
namespace OpenCarter\Acquiring\Core;

/** Only payment creation and lookup are required for every profile. */
interface PaymentCreator { public function create(array $intent); }
interface PaymentReader { /** @return Observation */ public function read($id); }
/** Local simulation only. Never submit to a payment or fiscal service. */
interface PaymentPreview { public function preview($amount, array $settings); }
interface PaymentRecovery { public function lookup($reference); }
interface HoldCapturer { public function capture(Adjustment $command); }
interface HoldReleaser { public function release(Adjustment $command); }
interface PaymentRefunder { public function refund(Adjustment $command); }
interface NotificationVerifier { public function verify(array $message); }
interface ClosingReceiptProvider { public function close($id, array $receipt); }
interface QrProvider { public function qr($id, $format); }
interface WalletProvider {
    public function walletStatus();
    public function walletLink($id, $version);
}
interface SavedCardProvider {
    public function charge($id, $binding, $ip);
    public function cards($customer);
    public function forget($customer, $binding);
}
interface ConnectionTester { public function diagnose(); }
interface ProviderFactory { public function connect($client); }

/** A null amount requests the bank's full remaining balance. */
final class Adjustment
{
    private $id;
    private $amount;
    private $receipt;
    private $request;

    public function __construct($id, $amount = null, $receipt = null, $request = null)
    {
        if (!is_scalar($id) || (string)$id === '' || ($amount !== null && (!is_int($amount) || $amount <= 0))) {
            throw new \InvalidArgumentException('Проверьте платёж и сумму операции.');
        }
        $this->id = (string)$id;
        $this->amount = $amount;
        $this->receipt = $receipt;
        $this->request = $request;
    }

    public function id() { return $this->id; }
    public function amount() { return $this->amount; }
    public function receipt() { return $this->receipt; }
    public function requestId() { return $this->request; }
}

/** Evidence is private to the provider's compatibility layer. Never log the full observation. */
final class Observation
{
    private $phase;
    private $amount;
    private $evidence;

    public function __construct($phase, $amount, array $evidence)
    {
        $this->phase = $phase;
        $this->amount = $amount;
        $this->evidence = $evidence;
    }

    public function phase() { return $this->phase; }
    public function amount() { return $this->amount; }
    public function evidence() { return $this->evidence; }
}

interface ReceiptComposer
{
    public function group();
    public function compose(array $sale,$kind,$permission);
}
interface FiscalSubmitter { public function submit($key, array $document); }
interface FiscalStatusSource {}
interface FiscalLookup extends FiscalStatusSource
{
    public function lookup($key,$reference,$kind,$amount);
}
interface FiscalReader extends FiscalStatusSource { public function status($key); }
interface MarkPermission { public function verifySale(array $item, $code); }
interface SettlementReader { public function settlements($source); }
interface SubscriptionProvider {
    public function subscribe(array $intent);
    public function subscription($id);
    public function cancelSchedule($id);
    public function chargeCycle($id, $amount);
}
