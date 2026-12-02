    private function addCheckoutHistory(int $orderId, int $statusId, string $comment, bool $notify): void
    {
        // 4.0's core mail/order listener can print a warning for digital orders without a shipping method.
        // Model events still run and exceptions still propagate. Keep their incidental output out of bank and JSON responses.
        ob_start();
        try {
            $this->model_checkout_order->addHistory($orderId, $statusId, $comment, $notify);
        } finally {
            ob_end_clean();
        }
    }
