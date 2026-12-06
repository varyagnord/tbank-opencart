<?php
require __DIR__ . '/../upload/system/library/tbank/TbankMarkingPolicy.php';
require __DIR__ . '/../upload/system/library/tbank/TbankCatalogGtins.php';
if (!getenv('TBANK_TEST_DATABASE')) {
    fwrite(STDERR, "Set TBANK_TEST_DATABASE to run the catalog integration test.\n");
    exit(2);
}
define('DB_PREFIX','mark_catalog_');
class FixtureDB {
    public $sql;
    public function __construct() { $this->sql = new mysqli(getenv('TBANK_TEST_HOST') ?: '127.0.0.1', getenv('TBANK_TEST_USER'),
        getenv('TBANK_TEST_PASSWORD'), getenv('TBANK_TEST_DATABASE'), (int)(getenv('TBANK_TEST_PORT') ?: 3306)); }
    public function query($q) { $r=$this->sql->query($q); $rows=$r->fetch_all(MYSQLI_ASSOC); return (object)['rows'=>$rows,'row'=>$rows[0]??[]]; }
}
$db=new FixtureDB();
foreach (['product'=>'product_id int,erp_is_marked tinyint(1)', 'product_to_store'=>'product_id int,store_id int',
'category_path'=>'category_id int,path_id int','product_to_category'=>'category_id int,product_id int',
'attribute'=>'attribute_id int','product_attribute'=>'attribute_id int,language_id int,product_id int,text varchar(20)'] as $table=>$definition)
    $db->sql->query('CREATE TEMPORARY TABLE '.DB_PREFIX.$table.' ('.$definition.')');
foreach (['product'=>'(1,1),(2,0),(3,0),(4,1)','product_to_store'=>'(1,0),(2,0),(3,1),(4,0)', 'category_path'=>'(10,3),(10,10)',
'product_to_category'=>'(10,2),(10,4)','attribute'=>'(5)','product_attribute'=>"(5,1,1,'Да'),(5,1,2,'Нет'),(5,1,3,'неизвестно'),(5,2,2,'Да')"] as $table=>$rows)
    $db->sql->query('INSERT INTO '.DB_PREFIX.$table.' VALUES '.$rows);
$products=[];for ($i=1;$i<=5;$i++) $products[]=['order_product_id'=>10+$i,'product_id'=>$i];
$input=['attribute'=>'5','language'=>1,'yes'=>'Да','no'=>'Нет','categories'=>'3'];
$p=TbankMarkingPolicy::form($input,[]);
function equal($got,$expected){if ($got!==$expected) throw new Exception(json_encode([$got,$expected],JSON_UNESCAPED_UNICODE));}
equal(TbankMarkingPolicy::classify($db,$products,$p),[11=>'required',12=>'plain',13=>'unknown',14=>'required',15=>'unknown']);
$p=TbankMarkingPolicy::form(['attribute'=>'erp_is_marked','yes'=>'1','no'=>'0', 'marked'=>'2','plain'=>'4'],[]);
TbankMarkingPolicy::validateCatalog($db,0,$p);
equal(TbankMarkingPolicy::classify($db,$products,$p),[11=>'required',12=>'required',13=>'plain',14=>'plain',15=>'unknown']);
$p=TbankMarkingPolicy::form(['categories'=>'3','default_plain'=>1],[]);
equal(TbankMarkingPolicy::classify($db,$products,$p),[11=>'plain',12=>'required',13=>'plain',14=>'required',15=>'unknown']);
$p['marked']=[3];try {TbankMarkingPolicy::validateCatalog($db,0,$p);throw new Exception('Accepted wrong store');} catch(RuntimeException $e){}
$db->sql->query("ALTER TABLE " . DB_PREFIX . "product ADD upc varchar(14), ADD ean varchar(14)");
$db->sql->query("UPDATE " . DB_PREFIX . "product SET upc='036000291452', ean='0036000291452' WHERE product_id=1");
$db->sql->query("UPDATE " . DB_PREFIX . "product SET upc='036000291452', ean='96385074' WHERE product_id=2");
$catalog = TbankCatalogGtins::forOrder($db, $products, [11 => '00000096385074']);
equal($catalog[11], ['gtin' => '00000096385074']);
equal(isset($catalog[12]['problem']), true);
equal(TbankCatalogGtins::identity($catalog, 13, false), []);
equal(isset(TbankCatalogGtins::identity($catalog, 13, true)['problem']), true);
equal(TbankCatalogGtins::forOrder($db, $products)[11], ['gtin' => '00036000291452']);
echo "Catalog DB passed for native attribute, language, unknown/deleted, ERP flag, category subtree, scoped bulk exceptions.\n";
