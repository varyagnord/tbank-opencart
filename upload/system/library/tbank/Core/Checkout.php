<?php
namespace OpenCarter\Acquiring\Core;

interface AttemptRepository
{
    public function reserveInit(int $orderId, int $storeId, array $transaction): bool;
    public function finishInit(array $intent): void;
    public function pendingInit(int $orderId): ?array;
    public function postponeInit(array $intent): void;
}
interface ClosingQueue
{
    public function queueClosing(int $orderId, int $storeId, int $statusId): void;
    public function finishClosing(array $job): void;
    public function postponeClosing(array $job): void;
}
interface CreationDecoder
{
    /** A rejection is definitive only with provider-specific proof. */
    public function decode(array $response, $reference, $profile, $amount);
}

final class Creation
{
    private $state;
    private $id;
    private $url;

    private function __construct($state, $id = '', $url = '')
    {
        $this->state = $state;
        $this->id = $id;
        $this->url = $url;
    }

    public static function pending() { return new self('pending'); }
    public static function rejected() { return new self('rejected'); }
    public static function created($id, $url) { return new self('created', $id, $url); }
    public function state() { return $this->state; }
    public function id() { return $this->id; }
    public function url() { return $this->url; }
}

/** Only the first owner of a durable reservation can contact the provider. */
final class StartPayment
{
    private $attempts;
    private $creator;
    private $decoder;

    public function __construct(AttemptRepository $attempts, PaymentCreator $creator, CreationDecoder $decoder)
    {
        $this->attempts = $attempts;
        $this->creator = $creator;
        $this->decoder = $decoder;
    }

    public function start($orderId, $storeId, $reference, $profile, $amount, array $snapshot, array $request, callable $save)
    {
        if (!$this->attempts->reserveInit($orderId, $storeId, $snapshot)) {
            return Creation::pending();
        }
        $result = $this->decoder->decode($this->creator->create($request), $reference, $profile, $amount);
        // Keep the reservation on transport failure, identity mismatch or incomplete persistence.
        if ($result->state() === 'pending' || ($result->state() === 'created' && !$save($result))) {
            return Creation::pending();
        }
        $this->attempts->finishInit(['order_id' => $orderId, 'reference' => $reference]);
        return $result;
    }
}
