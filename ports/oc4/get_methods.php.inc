    public function getMethods(array $address = []): array
    {
        if (!$this->config->get('payment_tbank_status') || $this->cart->hasSubscription()) {
            return [];
        }
        $totals = [];
        $taxes = $this->cart->getTaxes();
        $total = 0;
        $this->load->model('checkout/cart');
        ($this->model_checkout_cart->getTotals)($totals, $taxes, $total);
        $method = $this->getMethod($address, $total);
        if (!$method) {
            return [];
        }
        return [
            'code' => 'tbank',
            'name' => $method['title'],
            'option' => ['tbank' => ['code' => 'tbank.tbank', 'name' => $method['title']]],
            'sort_order' => $method['sort_order'],
        ];
    }
