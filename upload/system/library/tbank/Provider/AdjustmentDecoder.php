<?php
namespace OpenCarter\Tbank\Provider;
use OpenCarter\Acquiring\Core;
use OpenCarter\Acquiring\Core\AdjustmentResult;

final class AdjustmentDecoder implements Core\AdjustmentDecoder
{
    private $terminal;
    private $amount;

    public function __construct($terminal, $amount)
    {
        $this->terminal = $terminal;
        $this->amount = $amount;
    }

    public function decode($action, Core\Adjustment $request, array $response)
    {
        $state = AdjustmentResult::UNKNOWN;
        $attributed = empty($response['_transport_error']) && ($response['ErrorCode'] ?? '') !== 'INVALID_JSON'
            && (!isset($response['PaymentId']) || (string)$response['PaymentId'] === $request->id())
            && (!isset($response['TerminalKey']) || $this->terminal === null || (string)$response['TerminalKey'] === $this->terminal);
        if ($attributed && ($response['Success'] ?? null) === false
            && isset($response['ErrorCode']) && (string)$response['ErrorCode'] !== '0') {
            $state = AdjustmentResult::REJECTED;
        }
        if ($attributed && ($response['Success'] ?? null) === true && !empty($response['Status'])
            && (string)($response['ErrorCode'] ?? '0') === '0') {
            if ($action !== 'capture' || ($response['Status'] === 'CONFIRMED'
                && (!isset($response['Amount']) || (string)$response['Amount'] === (string)$this->amount)
                && (!isset($response['NewAmount']) || (string)$response['NewAmount'] === (string)$this->amount))) {
                // Refund and release still require reconciliation of the reported balance.
                $state = AdjustmentResult::ACCEPTED;
            }
        }
        return new AdjustmentResult($state, $response);
    }
}
