<?php
// Included by dual-products.py after loading the two packaged libraries.
class Model
{
    public $config, $load, $language, $cart, $request, $session, $model_checkout_cart, $currency, $db;
    public $values = array(), $server = array(), $data = array(), $subscription = false;
    public function __construct()
    {
        $this->cart = $this->request = $this->session = $this->language = $this->config = $this->load = $this;
        $this->model_checkout_cart = (object)array('getTotals'=>function (&$totals, &$taxes, &$total) { $total = 10; });
    }
    public function language($route) {}
    public function model($route) {}
    public function has($key) { return isset($this->values[$key]); }
    public function get($key) { return $this->has($key) ? $this->values[$key] : null; }
    public function hasSubscription() { return $this->subscription; }
    public function getTaxes() { return array(); }
}
class_alias('Model', 'Opencart\System\Engine\Model');
$early = version_compare(VERSION, '2.2', '<');
$prefix = version_compare(VERSION, '3', '<') ? '' : 'payment_';
foreach (array('tbank', 'acqdemo') as $code) {
    $base = $modern ? '/qa/'.$code.'/catalog/model/' : '/qa/catalog/model/';
    require $base.($early || $modern ? '' : 'extension/').'payment/'.$code.'.php';
    $class = $modern ? 'Opencart\\Catalog\\Model\\Extension\\'.ucfirst($code).'\\Payment\\'.ucfirst($code)
                     : ($early ? 'ModelPayment' : 'ModelExtensionPayment').ucfirst($code);
    $model = new $class();
    $key = $prefix.$code.'_';
    $model->values = array($key.'status'=>1, $key.'title'=>'QA', $key.'sort_order'=>3, 'config_currency'=>'RUB',
        $key.'enable_card'=>0, $key.'enable_tpay'=>0, $key.'enable_sbp_qr'=>1);
    $method = $modern ? $model->getMethods(array()) : $model->getMethod(array(), 10);
    if (empty($method) || $method['code'] !== $code || isset($method['option']) !== $modern) throw new Exception('Missing method '.$code);
    if ($modern) {
        $model->subscription = true;
        if ($model->getMethods(array())) throw new Exception('Unexpected subscription support');
        $model->subscription = false;
    }
    if ($code === 'tbank') {
        foreach (array(array('full',9.99,false), array('full',10,true), array('percent',33.3,false),
            array('percent',33.34,true), array('fixed',100,false)) as $case) {
            $model->values[$key.'amount_mode'] = $case[0];
            $model->values[$key.'prepayment_fixed'] = 9;
            if ((bool)$model->getMethod(array(),$case[1]) !== $case[2]) throw new Exception('SBP threshold '.json_encode($case));
        }
        $model->values[$key.'enable_card'] = 1;
        if (!$model->getMethod(array(),9)) throw new Exception('Card hidden');
        $model->values[$key.'enable_card'] = $model->values[$key.'enable_sbp_qr'] = 0;
        if ($model->getMethod(array(),100)) throw new Exception('Disabled channels');
    } else {
        $model->data['currency'] = 'USD';
        if ($model->getMethod(array(),10)) throw new Exception('Preview with unsupported currency');
    }
}
