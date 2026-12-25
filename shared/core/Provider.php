<?php
namespace OpenCarter\Acquiring\Core;
require_once __DIR__ . '/Checkout.php';
require_once __DIR__ . '/PaymentPolicy.php';
require_once __DIR__ . '/ApplyObservation.php';
require_once __DIR__ . '/Ports.php';

/** Factories come from the installed product, never from a request or a stored class name. */
final class Registry
{
    private $factories;

    public function __construct(array $factories)
    {
        foreach ($factories as $key => $factory) {
            if (!$factory instanceof ProviderFactory || !preg_match('/^[a-z][a-z0-9_]*$/D', $key)) {
                throw new \InvalidArgumentException('Некорректный провайдер.');
            }
        }
        $this->factories = $factories;
    }

    public function connect($key, $client)
    {
        if (!isset($this->factories[$key])) {
            throw new \DomainException('Провайдер платежа недоступен.');
        }
        $provider = $this->factories[$key]->connect($client);
        if (!$provider instanceof Provider) {
            throw new \LogicException('Неверная конфигурация провайдера.');
        }
        return $provider;
    }
}

final class Provider
{
    private $ports = [];
    private $policies;

    public function __construct(PaymentCreator $creator, PaymentReader $reader, array $optional = [], array $policies = [])
    {
        $this->policies = $policies;
        $this->ports = ['create' => $creator, 'read' => $reader];
        $contracts = [
            'preview' => PaymentPreview::class, 'lookup' => PaymentRecovery::class, 'capture' => HoldCapturer::class,
            'release' => HoldReleaser::class, 'refund' => PaymentRefunder::class,
            'verify' => NotificationVerifier::class, 'close' => ClosingReceiptProvider::class,
            'qr' => QrProvider::class, 'wallet' => WalletProvider::class,
            'cards' => SavedCardProvider::class, 'diagnose' => ConnectionTester::class,
        ];
        foreach ($optional as $key => $adapter) {
            if (!isset($contracts[$key]) || !is_object($adapter) || !is_a($adapter, $contracts[$key])) {
                throw new \LogicException('Отсутствует обработчик возможности провайдера.');
            }
            $this->ports[$key] = $adapter;
        }
    }

    public function supports($key) { return isset($this->ports[$key]); }

    public function port($key)
    {
        if (!$this->supports($key)) {
            throw new \DomainException('Действие недоступно для этого профиля.');
        }
        return $this->ports[$key];
    }

    /** Effective scope can narrow a contract, never grant an unimplemented capability. */
    public function decision($action, $phase, $partial = false, array $restrictions = [])
    {
        if (!$this->supports($action) || empty($this->policies[$action])) return 'unsupported';
        $rule = $this->policies[$action];
        if ($partial && empty($rule['partial'])) return 'full_only';
        if (!in_array($phase, $rule['phases'], true)) return 'wrong_phase';
        foreach ($restrictions as $reason => $permitted) {
            if ($permitted !== true) return (string)$reason;
        }
        return 'allowed';
    }

    public function read($id)
    {
        return $this->port('read')->read($id);
    }

    public function adjust($action, Adjustment $command)
    {
        switch ($action) {
            case 'capture': return $this->port('capture')->capture($command);
            case 'release': return $this->port('release')->release($command);
            case 'refund': return $this->port('refund')->refund($command);
            default: throw new \DomainException('Неизвестная операция.');
        }
    }
}
