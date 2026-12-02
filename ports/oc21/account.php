<?php
/** Native OpenCart 2.1 layout module. Payment settings govern its visibility. */
class ControllerModuleTbank extends Controller
{
    public function index()
    {
        $route = isset($this->request->get['route']) ? $this->request->get['route'] : '';
        if (!$this->customer->isLogged() || !in_array($route, ['account/account', 'account/order/info'], true)) {
            return '';
        }
        return $this->load->controller('payment/tbank/accountBlock');
    }
}
