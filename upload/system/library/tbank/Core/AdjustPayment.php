<?php
namespace OpenCarter\Acquiring\Core;

interface AdjustmentJournal
{
    /** Persist the uncertainty marker before the first byte leaves the process. */
    public function begin($id);
    public function rejected($id);
}

interface AdjustmentDecoder
{
    /** @return AdjustmentResult */
    public function decode($action, Adjustment $request, array $response);
}

final class AdjustmentResult
{
    const ACCEPTED = 'accepted';
    const REJECTED = 'rejected';
    const UNKNOWN = 'unknown';
    private $state;
    private $evidence;

    public function __construct($state, array $evidence)
    {
        if (!in_array($state, [self::ACCEPTED, self::REJECTED, self::UNKNOWN], true)) {
            throw new \LogicException('Invalid adjustment outcome');
        }
        $this->state = $state;
        $this->evidence = $evidence;
    }

    public function state() { return $this->state; }
    public function evidence() { return $this->evidence; }
}

/** Called under the same payment lock as reconciliation. The final ledger write acknowledges success. */
final class AdjustPayment
{
    private $provider;
    private $journal;
    private $decoder;

    public function __construct(Provider $provider, AdjustmentJournal $journal, AdjustmentDecoder $decoder)
    {
        $this->provider = $provider;
        $this->journal = $journal;
        $this->decoder = $decoder;
    }

    public function execute($action, Adjustment $request, $phase, $blocked)
    {
        $decision = $this->provider->decision($action, $phase, $request->amount() !== null, ['pending' => !$blocked]);
        if ($decision !== 'allowed') {
            throw new \DomainException('Действие недоступно. Сначала сверьте платёж.');
        }
        $this->journal->begin($request->id());
        $response = $this->provider->adjust($action, $request);
        $result = $this->decoder->decode($action, $request, $response);
        if ($result->state() === AdjustmentResult::REJECTED) {
            $this->journal->rejected($request->id());
        }
        return $result;
    }
}
