<?php
namespace OpenCarter\Acquiring\Core;

/** No network, bank credentials or store mutations. One simulation belongs to one request. */
final class DemoGateway implements PaymentCreator, PaymentReader, PaymentPreview, ProviderFactory
{
    private $payments = [];

    public function connect($client)
    {
        return new Provider($this, $this, ['preview'=>$this]);
    }

    public function preview($amount, array $settings)
    {
        $payment = $this->create(['amount'=>$amount, 'scenario'=>$settings['scenario']]);
        return $this->read($payment['id']);
    }

    public function create(array $intent)
    {
        $scenario = $intent['scenario'] ?? '';
        if (!in_array($scenario, ['paid', 'declined', 'pending'], true) || !is_int($intent['amount']) || $intent['amount'] < 1) {
            throw new \InvalidArgumentException('Проверьте сценарий и сумму.');
        }
        $id = 'demo-'.bin2hex(random_bytes(8));
        $this->payments[$id] = new Observation($scenario, $intent['amount'], []);
        return ['id'=>$id];
    }

    public function read($id)
    {
        return $this->payments[$id] ?? new Observation('unknown', null, []);
    }
}

return new DemoGateway();
