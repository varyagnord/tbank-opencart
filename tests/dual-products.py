"""Check independently distributed products together with the PHP images used by archives.sh."""
from pathlib import Path
import subprocess
import sys
import tempfile
import zipfile

packages = Path(sys.argv[1])
matrix = Path(__file__).with_name('archives.sh').read_text().split("<<'MATRIX'\n")[1].split('\nMATRIX')[0]
program = r"""
define('VERSION', $argv[1]);
define('DIR_SYSTEM', '/qa/system/');
define('DIR_EXTENSION', '/qa/');
$modern = version_compare(VERSION, '4', '>=');
$bank = $modern ? '/qa/tbank/system/library/tbank/' : DIR_SYSTEM.'library/tbank/';
$demo = $modern ? '/qa/acqdemo/system/library/acqdemo/' : DIR_SYSTEM.'library/acqdemo/';
require $bank.'TbankApi.php';
require $demo.'Module.php';
$third = $modern ? '/qa/tochka/system/library/tochka/' : DIR_SYSTEM.'library/tochka/';
if (is_file($third.'Module.php')) require $third.'Module.php';
class ConfigFixture {
    public $enabled = false;
    public $scenario;
    public function get($key) {
        if (substr($key, -7)==='_status') return $this->enabled;
        if (substr($key, -9)==='_scenario') return $this->scenario;
    }
}
$config = new ConfigFixture();
if (is_file($third.'Module.php')) {
    $acq = new OpenCarter\Tochka\Core\Module($config);
    if ($acq->method(10) || $acq->provider->supports('release') ||
        !$acq->provider->services()->supports('settlements') ||
        $acq->provider->decision('capture','held',true)!=='full_only') exit(7);
    if ($acq->provider->port('verify')->verify(['raw'=>'invalid'])) exit(8);
    $main = OpenCarter\Tbank\Provider\Bank::module();
    $form = OpenCarter\Tbank\Provider\Bank::form('sample_',array(
        'order_statuses'=>array(array('order_status_id'=>17,'name'=>'A <script> & B')),
        'sample_order_status_new'=>17
    ));
    if ($form['acquiring_sections']!==$main->sections() || count($form['status_fields'])!==6) exit(41);
    foreach ($form['status_fields'] as $status) {
        $html = $status['input'];
        if (strpos($html,'name="sample_'.$status['key'].'"')===false ||
            strpos($html,'js-tbank-order-status-select')===false ||
            strpos($html,'A &lt;script&gt; &amp; B')===false ||
            ($status['key']==='order_status_new')!==(strpos($html,'value="17" selected')!==false)) exit(42);
    }
    $scope = $acq->module->sections();
    if (array_keys($scope)!==array_keys($main->sections())) exit(9);
    $left = OpenCarter\Tbank\Core\Controls::navigation($main,'example',array(),$scope,'connection');
    $right = OpenCarter\Tochka\Core\Controls::navigation($acq->module,'example',array(),$scope,'connection');
    if ($left!==$right || substr_count($left,'role="tab"')!==7) exit(10);
    foreach (array('navigation.js','navigation.css') as $asset) {
        if (file_get_contents($bank.'Presentation/'.$asset)!==file_get_contents($third.'Presentation/'.$asset)) exit(11);
    }
    $profile = $acq->profile;
    $profile['sections']['transactions'] = array('release');
    $profile['sections']['fiscal'] = array('service.fiscalSubmit');
    $limited = new OpenCarter\Tochka\Core\PaymentModule($acq->provider,$profile);
    $visible = $limited->sections();
    $fields = $limited->fields();
    if (isset($visible['transactions']) || isset($visible['fiscal']) || isset($fields['fiscal'])) exit(12);
    if ($limited->allows('close') || $limited->allows('release') || $limited->allows('sync')) exit(13);
    if (array_filter($acq->module->adminCommands(array()))) exit(14);
    $role = array('edit'=>true,'orders'=>true,'connected'=>true);
    $allowed = $acq->module->adminCommands($role);
    if (!$allowed['registry'] || $allowed['refund'] || $allowed['sync']) exit(15);
    $allowed = $acq->module->adminCommands($role+array('modifyOrder'=>true,'refund'=>true));
    if (!$allowed['refund'] || !$allowed['sync'] || $allowed['capture']) exit(16);
}
if ((new OpenCarter\Acqdemo\Core\Module($config))->method(10)) exit(2);
$sample=new OpenCarter\Acqdemo\Core\Module($config);
if (isset($sample->module->fields()['fiscal'])) exit(71);
$profile=$sample->profile;
$profile['receipts']=['bank'=>'Demo','direct'=>['sale']];
$form=new OpenCarter\Acqdemo\Core\PaymentModule($sample->provider,
    OpenCarter\Acqdemo\Core\ReceiptOptions::expand($profile,$sample->provider));
if (array_keys($form->fields()['fiscal']['choices'])!==['bank'] || isset($form->fields()['object']['choices']['marked'])) exit(72);
try { $form->normalize(['fiscal'=>'sale'],''); exit(73); } catch (InvalidArgumentException $expected) {}
$config->enabled = true;
foreach (array('paid','pending','declined') as $scenario) {
    $config->scenario = $scenario;
    $app = new OpenCarter\Acqdemo\Core\Module($config);
    $method = $app->method(10);
    if ($method['code'] !== 'acqdemo' || isset($method['option']) !== $modern) exit(3);
    if (strpos($app->preview(1000), 'data-phase="'.$scenario.'"') === false) exit(4);
}
$config->scenario = 'retired';
if ((new OpenCarter\Acqdemo\Core\Module($config))->method(10)) exit(6);
if (!class_exists('OpenCarter\Tbank\Core\Provider',false)) exit(5);

"""
program += Path(__file__).with_name('packaged-methods.php').read_text().split('<?php', 1)[1]

program += '''echo VERSION.' / PHP '.PHP_VERSION." OK\\n";'''
for line in matrix.splitlines():
    container, version, path = line.split()
    modern = path == '4'
    with tempfile.TemporaryDirectory() as directory:
        root = Path(directory)
        products = ['acqdemo','tbank']
        if (packages/'tochka').is_dir():
            products.append('tochka')
        for code in products:
            mask = code + ('.ocmod.zip' if modern else '_opencart' + path[:2] + '*.zip')
            archive, = (packages / code).glob(mask)
            with zipfile.ZipFile(archive) as data:
                for name in data.namelist():
                    content = data.read(name)
                    if code == 'acqdemo' and b'tbank' in (name.encode()+content).lower():
                        raise ValueError('Bank dependency in ' + name)
                    if name.endswith('.php') and b'OpenCarter\\Acquiring\\Core' in content:
                        raise ValueError('Unscoped class in ' + name)
                    target = root/code/name if modern else root/name
                    if target.exists():
                        raise ValueError('Collision ' + name)
                    target.parent.mkdir(parents=True, exist_ok=True)
                    target.write_bytes(content)
        image = subprocess.check_output(['docker','inspect',container,'--format','{{.Image}}'], text=True).strip()
        mount = root if modern else root/'upload'
        command = ['docker','run','--rm','--network','none','--entrypoint','sh',
                   '-v',f'{mount}:/qa:ro',image,'-ec']
        subprocess.run(command + [r"""
            skip='*/acqdemo_native/*'
            if php -r 'exit(PHP_VERSION_ID >= 70200 ? 0 : 1);'; then skip='*/acqdemo_legacy/*'; fi
            find /qa -name '*.php' -path '*acqdemo*' ! -path "$skip" -print | while read -r f; do
                php -l "$f" >/dev/null || { echo "$f"; exit 1; }
            done
            skip='*/tochka_native/*'
            if php -r 'exit(PHP_VERSION_ID >= 70200 ? 0 : 1);'; then skip='*/tochka_legacy/*'; fi
            find /qa -name '*.php' -path '*tochka*' ! -path "$skip" -print | while read -r f; do
                php -l "$f" >/dev/null || { echo "$f"; exit 1; }
            done
            exec php -r "$1" "$2"
        """, 'qa', program, version], check=True)
