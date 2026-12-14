<?php
declare(strict_types=1);
define('STUDIO_OPS', true);
const APP_VERSION = 'accepted-offer-sales-test';
require dirname(__DIR__).'/public/app/schema.php';
require dirname(__DIR__).'/public/app/artworks.php';
require dirname(__DIR__).'/public/app/modules.php';
require dirname(__DIR__).'/public/app/studio_time.php';
function db(): PDO { return $GLOBALS['offer_sales_pdo']; }
function verify_csrf(): void { if (($_POST['_csrf']??'')!=='fixture') throw new InvalidArgumentException('Invalid token'); }
function flash(string $type,string $message): void { $GLOBALS['flashes'][]=[$type,$message]; }
function redirect(string $url): void { $GLOBALS['redirects'][]=$url; }
function url(string $page,array $params=[]): string { return '/?'.http_build_query(['page'=>$page]+$params); }
function audit_event(mixed ...$args): void {}
function notify_sale_recorded(mixed ...$args): void {}
function studio_setting(int $id,string $key,mixed $default=null): mixed { return $default; }
function h(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function check_offer_sale(bool $ok,string $message): void { if (!$ok) throw new RuntimeException($message.' '.json_encode($GLOBALS['flashes']??[])); echo "PASS: $message\n"; }
$host=getenv('STUDIO_TEST_DB_HOST')?:'127.0.0.1';
$port=(int)(getenv('STUDIO_TEST_DB_PORT')?:3307);
$user=getenv('STUDIO_TEST_DB_USER')?:'root';
$password=getenv('STUDIO_TEST_DB_PASSWORD')?:'root';
$database='studio_offer_sales_test_'.bin2hex(random_bytes(6));
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$server=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$password,$options);
$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$GLOBALS['offer_sales_pdo']=new PDO("mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",$user,$password,$options);
$pdo=db(); migrate($pdo);
create_initial_account($pdo,['email'=>'offers-one@example.test','password'=>'Fixture-only-2026!','display_name'=>'Artist One','studio_name'=>'Offers One']);
create_initial_account($pdo,['email'=>'offers-two@example.test','password'=>'Fixture-only-2026!','display_name'=>'Artist Two','studio_name'=>'Offers Two']);
$studios=$pdo->query('SELECT id,owner_user_id FROM studios ORDER BY id')->fetchAll();
$owner=['id'=>(int)$studios[0]['owner_user_id'],'studio_id'=>(int)$studios[0]['id']];
$other=['id'=>(int)$studios[1]['owner_user_id'],'studio_id'=>(int)$studios[1]['id']];
$pdo->prepare("INSERT INTO artworks(studio_id,created_by_user_id,inventory_id,title,category,year_created,medium_materials,price_minor,shipping_price_mode,shipping_charge_minor,shipping_terms_note,currency_code,created_at,updated_at) VALUES(?,?,'OFFER-SALE','Accepted offer work','Painting',2026,'Oil',250000,'separate',50000,'New artwork terms','USD',NOW(),NOW())")->execute([$owner['studio_id'],$owner['id']]);
$art=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO contacts(studio_id,name,email,created_at,updated_at) VALUES(?,'Collector','collector@example.test',NOW(),NOW())")->execute([$owner['studio_id']]);
$contact=(int)$pdo->lastInsertId();
$pdo->prepare("INSERT INTO private_prices(studio_id,artwork_id,contact_id,public_token,price_minor,shipping_minor,shipping_price_mode,shipping_terms_note,currency_code,status,created_at,updated_at) VALUES(?,?,?,?,125050,12345,'separate','Agreed offer terms','USD','active',NOW(),NOW())")->execute([$owner['studio_id'],$art,$contact,bin2hex(random_bytes(24))]);
$offer=(int)$pdo->lastInsertId();
$_SERVER['REQUEST_METHOD']='POST';
$_POST=['_csrf'=>'fixture','module_action'=>'accepted','private_price_id'=>$offer,'record_sale_now'=>'1'];
handle_module_page($owner,'private-prices');
$pending=accepted_offers_needing_sale($owner['studio_id']);
check_offer_sale(count($pending)===1,'Taken offer appears in sale reminders');
check_offer_sale(in_array(accepted_offer_sale_url($pending[0]),$GLOBALS['redirects'],true),'Record the sale now opens the specific offer form');
check_offer_sale(str_contains(accepted_offer_sale_url($pending[0]),'private_price_id='.$offer.'#record-a-sale'),'Today and Taken shortcut target the filled-in sale form');
$defaults=accepted_offer_sale_defaults($pending[0]);
check_offer_sale($defaults===['private_price_id'=>(string)$offer,'contact_id'=>(string)$contact,'artwork_amount'=>'1250.50','shipping_amount'=>'123.45'],'Offer defaults carry collector and exact amounts');
check_offer_sale(accepted_offers_needing_sale($other['studio_id'])===[],'Another studio cannot see the offer');
$base=['_csrf'=>'fixture','module_action'=>'create','artwork_id'=>$art,'private_price_id'=>$offer,'contact_id'=>$contact,'artwork_amount'=>'','shipping_amount'=>'','status'=>'unpaid','sold_on'=>gmdate('Y-m-d')];
$_POST=$base;handle_module_page($other,'sales');
check_offer_sale((int)$pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn()===0,'Another studio cannot save the linked sale');
$_POST=array_replace($base,['contact_id'=>0]);handle_module_page($owner,'sales');
check_offer_sale((int)$pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn()===0,'Mismatched collector cannot be linked to an accepted offer');
$_POST=$base;handle_module_page($owner,'sales');
$sale=$pdo->query('SELECT * FROM sales LIMIT 1')->fetch();
check_offer_sale($sale && (int)$sale['private_price_id']===$offer && (int)$sale['contact_id']===$contact,'Real handler saves sale linked to offer and collector');
check_offer_sale((int)$sale['artwork_minor']===125050 && (int)$sale['shipping_minor']===12345 && $sale['shipping_terms_note']==='Agreed offer terms','Saved price and shipping use frozen offer terms, not changed artwork terms');
check_offer_sale($sale['status']==='unpaid' && get_artwork($owner['studio_id'],$art)['availability_status']==='reserved','Waiting for payment records no payment and retains reservation');
check_offer_sale(accepted_offers_needing_sale($owner['studio_id'])===[],'Linked sale clears accepted offer reminder');
$_POST=$base;handle_module_page($owner,'sales');
check_offer_sale((int)$pdo->query('SELECT COUNT(*) FROM sales')->fetchColumn()===1,'Reusing the recorded offer is refused');
$pdo->exec('UPDATE sales SET private_price_id=NULL,archived_at=NOW()');
check_offer_sale(accepted_offers_needing_sale($owner['studio_id'])===[],'Older artwork-only sale also clears the reminder, including archived records');
$included=array_replace($pending[0],['shipping_minor'=>0,'shipping_price_mode'=>'included']);
check_offer_sale(accepted_offer_sale_shipping($included,'0.00')['mode']==='included','Unchanged zero keeps shipping included');
check_offer_sale(accepted_offer_sale_shipping($included,'12.00')['charge_minor']===1200,'Artist can deliberately change the sale shipping charge');
echo "Accepted offer sales database checks passed. Local fixtures retained: $database\n";
