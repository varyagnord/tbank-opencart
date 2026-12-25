<?php
namespace OpenCarter\Tbank\Platform;
use OpenCarter\Acquiring\Core;

/** Both OpenCart proxies expose the same persisted reconciliation marker. */
final class AdjustmentJournal implements Core\AdjustmentJournal
{
    private $model;

    public function __construct($model) { $this->model = $model; }

    public function begin($id) { $this->model->updateTransaction($id, ['reconcile_required' => 1]); }
    public function rejected($id) { $this->model->updateTransaction($id, ['reconcile_required' => 0]); }
}
